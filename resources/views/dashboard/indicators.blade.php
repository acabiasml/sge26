@extends('layouts.app')

@section('title', __('dashboard.indicators'))
@section('page-title', __('dashboard.indicators'))

@php
    $roleTotal = array_sum($roleChart['values']);
    $hasRoleChart = $roleTotal > 0;
    $hasStudentsChart = array_sum($studentsBySchoolChart['values']) > 0;
    $hasCalendarTypeChart = array_sum($calendarTypeChart['values']) > 0;
    $calendarChartColorVariables = array_map(
        fn (string $type): string => '--sge-chart-'.(array_key_exists($type, \App\Models\CalendarDay::TYPE_LABELS)
            ? str_replace('_', '-', $type)
            : 'outro'),
        $calendarTypeChart['types'] ?? []
    );
@endphp

@section('content')
    @can('manage-people')
        <div class="row">
            <div class="col-lg-6 mb-4">
                <section class="card sge-panel-card h-100" aria-labelledby="roles-chart-heading">
                    <div class="card-header sge-panel-header">
                        <div>
                            <h2 id="roles-chart-heading">{{ __('dashboard.people_by_role') }}</h2>
                            <p>{{ __('dashboard.active_roles_total', ['count' => number_format($roleTotal, 0, ',', '.')]) }}</p>
                        </div>
                    </div>
                    <div class="card-body">
                        @if ($hasRoleChart)
                            <div class="sge-chart-wrap" aria-hidden="true">
                                <canvas id="rolesChart"></canvas>
                            </div>
                            <div class="sr-only">
                                @foreach ($roleChart['labels'] as $index => $label)
                                    {{ __($label) }}: {{ $roleChart['values'][$index] ?? 0 }}.
                                @endforeach
                            </div>
                            <div class="sge-chart-list" aria-hidden="true">
                                @foreach ($roleChart['labels'] as $index => $label)
                                    <div>
                                        <span><span aria-hidden="true" style="display:inline-block;width:.8rem;height:.8rem;border-radius:50%;margin-right:.5rem;background:var({{ $roleChart['colorVariables'][$index] }})"></span>{{ __($label) }}</span>
                                        <strong>{{ number_format($roleChart['values'][$index] ?? 0, 0, ',', '.') }}</strong>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="text-muted mb-0">{{ __('dashboard.no_role_chart') }}</p>
                        @endif
                    </div>
                </section>
            </div>

            <div class="col-lg-6 mb-4">
                <section class="card sge-panel-card h-100" aria-labelledby="calendar-chart-heading">
                    <div class="card-header sge-panel-header">
                        <div>
                            <h2 id="calendar-chart-heading">{{ __('dashboard.month_days') }}</h2>
                            <p>{{ ucfirst($calendarMonth->translatedFormat('F/Y')) }}</p>
                            <p>{{ __('dashboard.day_type_distribution') }}</p>
                        </div>
                    </div>
                    <div class="card-body">
                        @if ($hasCalendarTypeChart)
                            <div class="sge-chart-wrap sge-chart-wrap-compact" aria-hidden="true">
                                <canvas id="calendarTypeChart"></canvas>
                            </div>
                            <div class="sge-chart-list">
                                @foreach ($calendarTypeChart['labels'] as $index => $label)
                                    <div>
                                        <span class="sge-chart-list-label">
                                            <span class="sge-chart-swatch" style="background-color: var({{ $calendarChartColorVariables[$index] }})" aria-hidden="true"></span>
                                            {{ __($label) }}
                                        </span>
                                        <strong>{{ number_format($calendarTypeChart['values'][$index] ?? 0, 0, ',', '.') }}</strong>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="text-muted mb-0">{{ __('dashboard.no_calendar_days') }}</p>
                        @endif
                    </div>
                </section>
            </div>
        </div>

        <section class="card sge-panel-card mb-4" aria-labelledby="students-school-heading">
            <div class="card-header sge-panel-header">
                <div>
                    <h2 id="students-school-heading">{{ __('dashboard.students_by_school') }}</h2>

                </div>
            </div>
            <div class="card-body">
                @if ($hasStudentsChart)
                    <div class="sge-chart-wrap sge-chart-wrap-wide" aria-hidden="true">
                        <canvas id="studentsBySchoolChart"></canvas>
                    </div>
                    <div class="table-responsive mt-3">
                        <x-livewire-table>
                        <table class="table table-sm sge-accessible-chart-table mb-0">
                            <caption class="sr-only">{{ __('dashboard.students_chart_data') }}</caption>
                            <thead>
                                <tr>
                                    <th>{{ __('dashboard.school') }}</th>
                                    <th class="text-right">{{ __('dashboard.students') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($studentsBySchoolChart['labels'] as $index => $label)
                                    <tr>
                                        <td>{{ __($label) }}</td>
                                        <td class="text-right">{{ number_format($studentsBySchoolChart['values'][$index] ?? 0, 0, ',', '.') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        </x-livewire-table>
                    </div>
                @else
                    <p class="text-muted mb-0">{{ __('dashboard.no_students_by_school') }}</p>
                @endif
            </div>
        </section>

        <script src="{{ asset('template/vendor/chart.js/Chart.min.js') }}"></script>
        <script>
            const themeColor = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
            const roleColorVariables = @json($roleChart['colorVariables']);
            const calendarColorVariables = @json($calendarChartColorVariables);
            const roleValues = @json($roleChart['values']);
            const calendarTypeValues = @json($calendarTypeChart['values']);
            const studentsBySchoolValues = @json($studentsBySchoolChart['values']);

            Chart.defaults.global.defaultFontFamily = getComputedStyle(document.body).fontFamily;
            Chart.defaults.global.defaultFontColor = themeColor('--sge-text');

            let rolesChart = null;
            if (document.getElementById('rolesChart') && roleValues.some((value) => value > 0)) {
                rolesChart = new Chart(document.getElementById('rolesChart'), {
                    type: 'doughnut',
                    data: {
                        labels: @json($roleChart['labels']),
                        datasets: [{
                            data: roleValues,
                            backgroundColor: roleColorVariables.map(themeColor),
                            borderColor: themeColor('--sge-paper'),
                            borderWidth: 3,
                        }],
                    },
                    options: {
                        maintainAspectRatio: false,
                        legend: { display: false },
                        cutoutPercentage: 68,
                        tooltips: {
                            callbacks: {
                                label: (tooltipItem, data) => `${data.labels[tooltipItem.index]}: ${data.datasets[0].data[tooltipItem.index]}`,
                            },
                        },
                    },
                });
            }

            let calendarChart = null;
            if (document.getElementById('calendarTypeChart') && calendarTypeValues.some((value) => value > 0)) {
                calendarChart = new Chart(document.getElementById('calendarTypeChart'), {
                    type: 'doughnut',
                    data: {
                        labels: @json($calendarTypeChart['labels']),
                        datasets: [{
                            data: calendarTypeValues,
                            backgroundColor: calendarColorVariables.map(themeColor),
                            borderColor: themeColor('--sge-paper'),
                            borderWidth: 3,
                        }],
                    },
                    options: {
                        maintainAspectRatio: false,
                        legend: { display: false },
                        cutoutPercentage: 64,
                    },
                });
            }

            let studentsChart = null;
            if (document.getElementById('studentsBySchoolChart') && studentsBySchoolValues.some((value) => value > 0)) {
                studentsChart = new Chart(document.getElementById('studentsBySchoolChart'), {
                    type: 'horizontalBar',
                    data: {
                        labels: @json($studentsBySchoolChart['labels']),
                        datasets: [{
                            label: @json(__('dashboard.students')),
                            data: studentsBySchoolValues,
                            backgroundColor: themeColor('--sge-green'),
                            borderColor: themeColor('--sge-green'),
                            borderWidth: 1,
                        }],
                    },
                    options: {
                        maintainAspectRatio: false,
                        legend: { display: false },
                        scales: {
                            xAxes: [{
                                ticks: {
                                    beginAtZero: true,
                                    precision: 0,
                                },
                                gridLines: { color: themeColor('--sge-border') },
                            }],
                            yAxes: [{
                                gridLines: { display: false },
                            }],
                        },
                    },
                });
            }

            window.matchMedia?.('(prefers-color-scheme: dark)')?.addEventListener?.('change', () => {
                Chart.defaults.global.defaultFontColor = themeColor('--sge-text');
                if (rolesChart) {
                    rolesChart.data.datasets[0].backgroundColor = roleColorVariables.map(themeColor);
                    rolesChart.data.datasets[0].borderColor = themeColor('--sge-paper');
                    rolesChart.update();
                }
                if (calendarChart) {
                    calendarChart.data.datasets[0].backgroundColor = calendarColorVariables.map(themeColor);
                    calendarChart.data.datasets[0].borderColor = themeColor('--sge-paper');
                    calendarChart.update();
                }
                if (studentsChart) {
                    studentsChart.data.datasets[0].backgroundColor = themeColor('--sge-green');
                    studentsChart.data.datasets[0].borderColor = themeColor('--sge-green');
                    studentsChart.options.scales.xAxes[0].gridLines.color = themeColor('--sge-border');
                    studentsChart.update();
                }
            });
        </script>
    @endcan
@endsection
