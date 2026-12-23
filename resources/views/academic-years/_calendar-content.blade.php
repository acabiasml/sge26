@php
    $calendarCodes = $calendarMonths->pluck('weeks')->collapse()->collapse()
        ->flatMap(fn (array $day): array => [$day['code'], $day['event_code']])->filter();
    $calendarLegend = \App\Models\CalendarDay::printLegend($calendarCodes);
@endphp

<div class="card shadow mb-3 sge-calendar-visual">
    <div class="card-header py-3">
        <h2 class="h6 m-0 font-weight-bold text-primary">{{ __('Calendário visual') }}</h2>
        @if ($calendarLegend)
            <div class="sge-calendar-legend small">
                @foreach ($calendarLegend as $code => $label)
                    <span><strong class="sge-calendar-code-mark" data-calendar-mark="{{ $code }}">{{ $code }}</strong> {{ __($label) }}</span>
                @endforeach
            </div>
        @endif
    </div>
    <div class="card-body">
        @include('academic-years._calendar-grid', ['months' => $calendarMonths, 'interactive' => $canChangeCalendar])
    </div>
</div>

@include('academic-years._calendar-summary', \App\Support\AcademicCalendarSummary::forYear($academicYear))
