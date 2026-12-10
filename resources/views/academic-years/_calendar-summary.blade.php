<section class="card shadow mb-4" aria-labelledby="calendar-summary-heading">
    <div class="card-header py-3">
        <h2 id="calendar-summary-heading" class="h6 m-0 font-weight-bold text-primary">{{ __('Resumo do calendário') }}</h2>
    </div>
    <div class="card-body">
        <p class="mb-2" data-calendar-totals>
            {{ __('Dias letivos') }} <strong>{{ $schoolDays }}</strong> · {{ __('Sábados letivos') }} <strong>{{ $schoolSaturdays }}</strong>
        </p>
        <dl class="sge-calendar-counts">
            @foreach (\App\Models\CalendarDay::TYPE_LABELS as $type => $label)
                <div><dt>{{ __($label) }}</dt><dd>{{ $counts->get($type, 0) }}</dd></div>
            @endforeach
        </dl>
        <div class="sge-calendar-summary-groups">
            @foreach ($groups as $key => $group)
                <details name="academic-calendar-summary" data-calendar-group="{{ $key }}">
                    <summary>{{ $group['label'] }} <span>{{ count($group['items']) }}</span></summary>
                    @if ($group['items'])
                        <ul>
                            @foreach ($group['items'] as $item)
                                <li>
                                    <span class="sge-calendar-range">
                                        <time datetime="{{ $item['start']->toDateString() }}">{{ $item['start']->format('d/m/Y') }}</time>
                                        @unless($item['start']->isSameDay($item['end']))
                                            {{ __('a') }} <time datetime="{{ $item['end']->toDateString() }}">{{ $item['end']->format('d/m/Y') }}</time>
                                        @endunless
                                    </span>
                                    <span>{{ $item['title'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="small text-muted m-0 p-2">{{ __('Sem registros.') }}</p>
                    @endif
                </details>
            @endforeach
        </div>
    </div>
</section>
