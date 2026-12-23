@php
    $months = $months ?? collect();
    $interactive = $interactive ?? false;
@endphp

<div class="sge-calendar-grid">
    @foreach ($months as $month)
        <section class="sge-calendar-month" aria-label="{{ __('Calendário de') }} {{ $month['label'] }}">
            <header class="sge-calendar-month-header">{{ $month['label'] }}</header>
            <div class="sge-calendar-weekdays" aria-hidden="true">
                @foreach (__('calendar.weekdays_short') as $weekday)
                <span>{{ $weekday }}</span>
            @endforeach
            </div>
            @foreach ($month['weeks'] as $week)
                <div class="sge-calendar-week">
                    @foreach ($week as $entry)
                        @php
                            $day = $entry['day'];
                            $type = $day?->type ?? 'empty';
                            $canEditDay = $interactive && $entry['in_academic_year'] && $entry['in_month'];
                            $tag = $canEditDay ? 'button' : 'div';
                            $label = collect([$entry['date']->format('d/m/Y'), $entry['label'], $day?->title])->filter()->join(' · ');
                            $classes = trim('sge-calendar-day sge-calendar-day-'.$type
                                .(! $entry['in_month'] ? ' is-outside-month' : '')
                                .(! $entry['in_academic_year'] ? ' is-outside-year' : '')
                                .($entry['period_class'] ? ' is-in-period '.$entry['period_class'] : ''));
                        @endphp

                        <{{ $tag }} class="{{ $classes }}" title="{{ $label }}"
                            @if ($canEditDay)
                                type="button"
                                data-calendar-day="{{ $entry['date']->toDateString() }}"
                                data-calendar-weekend="{{ $entry['date']->isWeekend() ? '1' : '0' }}"
                                data-calendar-type="{{ $day?->type ?? '' }}"
                                data-calendar-counts-as-school-day="{{ $day?->counts_as_school_day ? '1' : '0' }}"
                                data-calendar-day-title="{{ $day?->title ?? '' }}"
                                aria-label="{{ $label }}"
                            @endif
                        >
                            <span class="sge-calendar-date">{{ $entry['date']->format('j') }}</span>
                            <span class="sge-calendar-code">
                                <span class="sge-calendar-code-mark" data-calendar-mark="{{ rtrim($entry['code'], '*') }}">{{ $entry['code'] ?: '-' }}</span>
                                @if ($entry['event_code'])
                                    <span class="sge-calendar-code-mark" data-calendar-mark="{{ $entry['event_code'] }}">{{ $entry['event_code'] }}</span>
                                @endif
                            </span>
                        </{{ $tag }}>
                    @endforeach
                </div>
            @endforeach
        </section>
    @endforeach
</div>
