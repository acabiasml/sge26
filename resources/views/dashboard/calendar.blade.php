@extends('layouts.app')

@section('title', __('dashboard.school_calendar'))
@section('page-title', __('dashboard.school_calendar'))

@section('content')
    <section class="card sge-panel-card h-100" aria-labelledby="calendar-heading">
        <div class="card-header sge-panel-header">
            <div>
                <h2 id="calendar-heading">
                    {{ __('dashboard.month_calendar') }}
                    <span class="sr-only">{{ __('dashboard.month_school_calendars') }}</span>
                </h2>
                <p>{{ __('dashboard.month_summary', ['days' => $monthSchoolDayCount, 'birthdays' => $birthdays->count(), 'calendars' => $monthAcademicCalendars->count()]) }}</p>
            </div>
            <nav class="d-flex align-items-center" aria-label="{{ __('dashboard.calendar_navigation') }}">
                @if($calendarPreviousMonth)
                    <a class="btn btn-sm btn-outline-primary sge-icon-action mr-2" href="{{ route('dashboard.calendar', ['calendar_month' => $calendarPreviousMonth->format('Y-m')]) }}#calendar-heading" aria-label="{{ __('dashboard.view_month', ['month' => ucfirst($calendarPreviousMonth->translatedFormat('F Y'))]) }}" title="{{ __('dashboard.previous_month') }}"><i class="fas fa-chevron-left" aria-hidden="true"></i></a>
                @endif
                <strong class="text-nowrap">{{ ucfirst($calendarMonth->translatedFormat('F/Y')) }}</strong>
                @if($calendarNextMonth)
                    <a class="btn btn-sm btn-outline-primary sge-icon-action ml-2" href="{{ route('dashboard.calendar', ['calendar_month' => $calendarNextMonth->format('Y-m')]) }}#calendar-heading" aria-label="{{ __('dashboard.view_month', ['month' => ucfirst($calendarNextMonth->translatedFormat('F Y'))]) }}" title="{{ __('dashboard.next_month') }}"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
                @endif
            </nav>
            <div role="group" class="sge-calendar-legend" aria-label="{{ __('dashboard.calendar_legend') }}">
                <span><strong>L</strong> {{ __('dashboard.school_day') }}</span>
                <span><strong class="sge-dot sge-dot-orange"></strong> {{ __('dashboard.birthday') }}</span>
            </div>
        </div>
        <div class="card-body">
            @if ($monthAcademicCalendars->isNotEmpty() || $birthdays->isNotEmpty() || $weekBirthdays->isNotEmpty())
                @include('dashboard._combined-calendar', ['month' => $combinedCalendarMonth])

                <div class="sge-dashboard-subgrid mt-3">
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
                            <p class="text-muted mb-0">{{ __('dashboard.no_week_birthday') }}</p>
                        @endif
                    </section>
                </div>
            @else
                <p class="text-muted mb-0">{{ __('dashboard.no_calendar_or_birthday') }}</p>
            @endif
        </div>
    </section>
@endsection
