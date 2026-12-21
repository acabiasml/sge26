@extends('layouts.app')

@php
    $enrollment = $report['enrollment'];
    $student = $report['student'];
    $academicYear = $report['academicYear'];
    $schoolClass = $report['schoolClass'];
    $scoreLabel = function ($score, $date = null) use ($academicYear, $scoreView): string {
        if ($score === null || $score === '') {
            return '-';
        }

        if ($scoreView === 'conceitos') {
            $concept = $academicYear->school?->conceptForScore((float) $score, $date);

            return $concept?->shortLabel() ?? __('Conceito não definido');
        }

        return number_format((float) $score, 1, ',', '.');
    };
    $attendanceLabel = fn (?float $percentage): string => $percentage === null ? '-' : number_format($percentage, 1, ',', '.').'%';
    $componentStatus = function (array $summary) use ($report): string {
        if ($summary['component']->isReligiousEducation()) {
            return __('Não conta para aprovação');
        }

        if (\App\Support\ComponentApprovalCriteria::finalAverage($summary) === null) {
            return __('Em acompanhamento');
        }

        $criteria = \App\Support\ComponentApprovalCriteria::evaluate($summary, (float) $report['passingPoints']);
        return $criteria['passed'] ? __('Rendimento suficiente') : __('Rendimento insuficiente');
    };
    $friendlyConceptRange = function ($concept): string {
        $minimum = $concept->minimum_score !== null ? rtrim(rtrim(number_format((float) $concept->minimum_score, 1, ',', '.'), '0'), ',') : null;
        $maximum = $concept->maximum_score !== null ? rtrim(rtrim(number_format((float) $concept->maximum_score, 1, ',', '.'), '0'), ',') : null;

        if ($minimum === null && $maximum === null) {
            return __('para qualquer nota');
        }

        if ($minimum === null) {
            return ($concept->maximum_inclusive ? __('até ') : __('menor que ')).$maximum;
        }

        if ($maximum === null) {
            return ($concept->minimum_inclusive ? __('a partir de ') : __('maior que ')).$minimum;
        }

        return ($concept->minimum_inclusive ? __('de ') : __('maior que '))
            .$minimum
            .($concept->maximum_inclusive ? __(' até ') : __(' até menor que '))
            .$maximum;
    };
    $conceptLegend = $academicYear->school?->conceptsForDate($academicYear->ends_at ?? now()) ?? collect();
    $convalidations = $enrollment->periodConvalidations->sortByDesc('convalidated_at');
    $availableComponents = $report['courses']
        ->flatMap(fn ($course) => $course->components)
        ->unique('id')
        ->sortBy('name')
        ->values();
    $finalResultCalculator = app(\App\Support\StudentFinalResultCalculator::class);
    $resultIssuedDate = now('America/Cuiaba')->toDateString();
    $outcome = $finalResultCalculator->reportCardOutcome($report, $resultIssuedDate);
    $finalResultLabel = $outcome['label'];
    $pendingFinalResult = $finalResultCalculator->reportCardPendingDetails($report, $resultIssuedDate);
@endphp

@section('title', __('Boletim - ').$student->full_name)
@section('page-title', __('Boletim escolar'))

@section('page-actions')
    @if ($canChooseScoreView)
        <div class="sge-score-view-switch" role="group" aria-label="{{ __('Forma de visualização das notas') }}">
            <a class="btn btn-sm btn-{{ $scoreView === 'numeros' ? 'primary' : 'outline-primary' }}" @if($scoreView === 'numeros') aria-current="page" @endif href="{{ route('enrollments.report-card.show', ['enrollment' => $enrollment, 'notas' => 'numeros']) }}">{{ __('Números') }}</a>
            <a class="btn btn-sm btn-{{ $scoreView === 'conceitos' ? 'primary' : 'outline-primary' }}" @if($scoreView === 'conceitos') aria-current="page" @endif href="{{ route('enrollments.report-card.show', ['enrollment' => $enrollment, 'notas' => 'conceitos']) }}">{{ __('Conceitos') }}</a>
        </div>
    @endif
    @if(auth()->user()->canManageSchool($academicYear->school_id))
    <a target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary shadow-sm sge-icon-action" href="{{ route('enrollments.report-card.pdf', ['enrollment' => $enrollment, 'notas' => $scoreView]) }}" aria-label="{{ __('Emitir boletim em PDF') }}" title="{{ __('Boletim em PDF') }}">
        <i class="fas fa-file-pdf" aria-hidden="true"></i>
    </a>
    <a target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary shadow-sm sge-icon-action" href="{{ route('enrollments.individual-record.pdf', ['enrollment' => $enrollment, 'notas' => $scoreView]) }}" aria-label="{{ __('Emitir ficha individual em PDF') }}" title="{{ __('Ficha individual em PDF') }}">
        <i class="fas fa-file-alt" aria-hidden="true"></i>
    </a>
    @endif
    @if (auth()->user()->canManageSchool($academicYear->school_id))
        <a data-navigation-return class="btn btn-sm btn-outline-secondary shadow-sm sge-icon-action" href="{{ route('classes.enrollments.index', $schoolClass) }}" aria-label="{{ __('Voltar às matrículas') }}" title="{{ __('Voltar às matrículas') }}">
            <i class="fas fa-arrow-left" aria-hidden="true"></i>
        </a>
    @else
        <a data-navigation-return class="btn btn-sm btn-outline-secondary shadow-sm sge-icon-action" href="{{ route('student-diaries.index') }}" aria-label="{{ __('Voltar ao meu diário') }}" title="{{ __('Voltar ao meu diário') }}">
            <i class="fas fa-arrow-left" aria-hidden="true"></i>
        </a>
    @endif
@endsection

@section('content')
    <section class="sge-student-profile mb-4" aria-labelledby="report-card-title">
        <div class="sge-student-profile-main">
            <div class="sge-avatar-lg" aria-hidden="true">{{ mb_substr($student->social_name ?: $student->full_name, 0, 1) }}</div>
            <div>
                <div class="sge-page-kicker">{{ $academicYear->school?->name }}</div>
                <h2 id="report-card-title">{{ $student->social_name ?: $student->full_name }}</h2>
                <div class="sge-student-meta">
                    <span><i class="fas fa-school" aria-hidden="true"></i>{{ \App\Support\AcademicContextLabel::classWithStages($schoolClass->name, $report['courses']) }}</span>
                    <span><i class="fas fa-calendar-alt" aria-hidden="true"></i>{{ $academicYear->name }}</span>
                    <span><i class="fas fa-layer-group" aria-hidden="true"></i>{{ $report['courses']->pluck('name')->join(' + ') ?: __('Matriz não informada') }}</span>
                </div>
            </div>
        </div>
        <div class="sge-student-profile-status">
            <span class="badge badge-light">{{ __('Critérios') }}</span>
            <strong>{{ number_format((float) $report['passingPoints'], 1, ',', '.') }}</strong>
            <span>{{ __('pontos ·') }} {{ $report['minimumAttendance'] }}{{ __('% frequência') }}</span>
        </div>
    </section>

    @php
        $reportTabs = ['resumo' => ['label' => __('Resumo anual'), 'icon' => 'fa-chart-line']];
        foreach ($report['periodReports'] as $periodReport) {
            $reportTabs['periodo-'.$periodReport['period']->id] = ['label' => $periodReport['period']->name, 'icon' => 'fa-calendar-alt'];
        }
        if (auth()->user()->canManageSchool($academicYear->school_id)) {
            $reportTabs['origem'] = ['label' => __('Escola de origem'), 'icon' => 'fa-file-import', 'count' => $convalidations->count()];
        }
    @endphp
    <div>
        <x-section-tabs :tabs="$reportTabs" :label="__('Seções do boletim escolar')" />
        <div id="section-resumo" data-academic-panel="resumo" role="tabpanel">
    <section class="sge-dashboard-metrics mb-4" aria-label="{{ __('Resumo do boletim') }}">
        <article class="sge-metric-card sge-metric-blue">
            <div class="sge-metric-icon"><i class="fas fa-book-open" aria-hidden="true"></i></div>
            <span class="sge-metric-label">{{ __('Componentes') }}</span>
            <strong>{{ $report['annualComponents']->count() }}</strong>
            <span class="sge-metric-note">{{ __('no boletim') }}</span>
        </article>
        <article class="sge-metric-card sge-metric-green">
            <span class="sge-metric-label">{{ __('Frequência geral') }}</span>
            <strong>{{ $attendanceLabel($report['annualAttendance']['percentage']) }}</strong>
            <span class="sge-metric-note">{{ $report['annualAttendance']['absent'] }} {{ __('falta(s),') }} {{ $report['annualAttendance']['justified'] }} {{ __('justificada(s)') }}</span>
        </article>
        <article class="sge-metric-card sge-metric-orange">
            <div class="sge-metric-icon"><i class="fas fa-clipboard-list" aria-hidden="true"></i></div>
            <span class="sge-metric-label">{{ __('Períodos') }}</span>
            <strong>{{ $report['periods']->count() }}</strong>
            <span class="sge-metric-note">{{ __('avaliativos') }}</span>
        </article>
        <article class="sge-metric-card sge-metric-brown">
            <div class="sge-metric-icon"><i class="fas fa-user-check" aria-hidden="true"></i></div>
            <span class="sge-metric-label">{{ __('Visualização') }}</span>
            <strong>{{ $scoreView === 'conceitos' ? __('Conceitos') : __('Notas') }}</strong>
            <span class="sge-metric-note">{{ $scoreView === 'conceitos' ? __('sem números para estudante') : __('uso interno') }}</span>
        </article>
        <article class="sge-metric-card sge-metric-blue">
            <div class="sge-metric-icon"><i class="fas fa-user-graduate" aria-hidden="true"></i></div>
            <span class="sge-metric-label">{{ __('Matrícula') }}</span>
            <strong>{{ __($enrollment->statusLabel()) }}</strong>
            <span class="sge-metric-note">{{ __('Data da matrícula') }}: {{ $enrollment->enrolled_at?->format('d/m/Y') ?? __('data não informada') }}</span>
        </article>
        <article class="sge-metric-card sge-metric-green">
            <div class="sge-metric-icon"><i class="fas fa-award" aria-hidden="true"></i></div>
            <span class="sge-metric-label">{{ __('Resultado final') }}</span>
            <span class="h5 font-weight-bold text-break mb-0">{{ __($finalResultLabel ?? 'Cursando') }}</span>
            @if($outcome['dependencies'])
                <span class="sge-metric-note">{{ __('Componentes em progressão parcial') }}: {{ implode(', ', $outcome['dependencies']) }}</span>
            @else
                <span class="sge-metric-note">{{ __('situação na data da consulta') }}</span>
            @endif
        </article>
    </section>

    @if($pendingFinalResult['groups'] || $pendingFinalResult['missing_attendance'] || $pendingFinalResult['missing_dependency_limit'])
        <section class="alert alert-warning" role="status" aria-labelledby="pending-result-title">
            <h2 id="pending-result-title" class="h6">{{ __('Pendências que mantêm o resultado em apuração') }}</h2>
            <ul class="mb-0">
                @foreach($pendingFinalResult['groups'] as $pendingGroup)
                    @php($periodGroups = collect($pendingGroup['periods'])->groupBy(fn (array $period): string => $period['completed_assessments'].'/'.$period['total_assessments'])->values())
                    <li>
                        <strong>{{ implode(', ', $pendingGroup['components']) }}</strong>:
                        @foreach($periodGroups as $periodGroup)
                            @php($pendingPeriod = $periodGroup->first())
                            {{ $periodGroup->pluck('period')->join(', ') }} —
                            @if($pendingPeriod['total_assessments'] > 0)
                                {{ __(':completed/:total avaliações lançadas; faltam :missing.', [
                                    'completed' => $pendingPeriod['completed_assessments'],
                                    'total' => $pendingPeriod['total_assessments'],
                                    'missing' => max(0, $pendingPeriod['total_assessments'] - $pendingPeriod['completed_assessments']),
                                ]) }}
                            @else
                                {{ __('Sem avaliações cadastradas.') }}
                            @endif
                            @if(! $loop->last), @endif
                        @endforeach
                    </li>
                @endforeach
                @foreach($pendingFinalResult['attendance_messages'] as $message)
                    <li>{{ $message }}</li>
                @endforeach
                @if($pendingFinalResult['missing_dependency_limit'])
                    <li>{{ __('O limite de componentes para progressão parcial ainda não foi configurado pela escola.') }}</li>
                @endif
            </ul>
            @if($pendingFinalResult['missing_attendance'] && auth()->user()->canManageSchool($academicYear->school_id))
                <a href="{{ route('classes.enrollments.index', $enrollment->school_class_id) }}">{{ __('Conferir data de ingresso') }}</a>
                @if(array_key_exists('unbased_absences', $report['annualAttendance']))
                    · <a href="{{ route('enrollments.origin-sheet', $enrollment) }}">{{ __('Conferir ficha da escola de origem') }}</a>
                @endif
            @endif
        </section>
    @endif

    @if($conceptLegend->isNotEmpty())
        <section class="card shadow sge-panel-card mb-4" aria-labelledby="concept-legend-title">
            <div class="sge-panel-header">
                <div>
                    <h2 id="concept-legend-title">{{ __('Legenda dos conceitos') }}</h2>

                </div>
            </div>
            <div class="card-body">
                <div class="sge-component-badges">
                    @foreach($conceptLegend as $concept)
                        <span class="badge badge-light">{{ $concept->shortLabel() }} = {{ $concept->name }} ({{ $friendlyConceptRange($concept) }})</span>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="card shadow sge-panel-card mb-4" aria-labelledby="annual-summary-title">
        <div class="sge-panel-header">
            <div>
                <h2 id="annual-summary-title">{{ __('Resumo anual por componente') }}</h2>
                <p>{{ __('Soma dos pontos já calculados nos períodos e frequência efetiva, contando faltas justificadas como presença para aprovação.') }}</p>
            </div>
        </div>
        <div class="card-body table-responsive">
            <x-livewire-table>
            <table class="table table-sm">
                <thead>
                    <tr>
                        <th>{{ __('Componente') }}</th>
                        <th>{{ __('Área') }}</th>
                        <th class="text-center">{{ __('Pontos') }}</th>
                        <th class="text-center">{{ __('Média final') }}</th>
                        <th class="text-center">{{ __('Frequência') }}</th>
                        <th>{{ __('Situação') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($report['annualComponents'] as $summary)
                        <tr>
                            <td>{{ $summary['component']->name }}</td>
                            <td>@include('partials.knowledge-area-label', ['labelCourse'=>$summary['component']->course, 'labelArea' => $summary['component']->area])</td>
                            <td class="text-center">{{ $scoreView === 'conceitos' ? '-' : number_format((float) $summary['points'], 1, ',', '.') }}</td>
                            <td class="text-center"><strong>{{ $scoreLabel(\App\Support\ComponentApprovalCriteria::finalAverage($summary), $academicYear->ends_at) }}</strong></td>
                            <td class="text-center">{{ $attendanceLabel($summary['attendance']['percentage']) }}</td>
                            <td>{{ $componentStatus($summary) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6">{{ __('Nenhum componente no boletim.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
            </x-livewire-table>
        </div>
    </section>

        </div>

    @foreach($report['periodReports'] as $periodReport)
        @php($period = $periodReport['period'])
        <section id="section-periodo-{{ $period->id }}" data-academic-panel="periodo-{{ $period->id }}" role="tabpanel" class="card shadow sge-panel-card mb-4" aria-labelledby="period-report-{{ $period->id }}">
            <div class="sge-panel-header">
                <div>
                    <h2 id="period-report-{{ $period->id }}">{{ $period->name }}</h2>
                    <p>{{ $period->starts_at?->format('d/m/Y') }} {{ __('a') }} {{ $period->ends_at?->format('d/m/Y') }}</p>
                </div>
                <span class="badge badge-light">{{ __('Comportamento:') }} {{ ($periodReport['behavior'] ?? null)?->formattedScore() ?? '-' }}</span>
            </div>
            <div class="card-body">
                <div class="sge-period-result-grid">
                    @forelse($periodReport['components'] as $componentReport)
                        <article class="sge-period-result-card">
                            <header>
                                <strong>{{ $componentReport['component']->name }}</strong>
                                <span>@include('partials.knowledge-area-label', ['labelCourse'=>$componentReport['component']->course, 'labelArea' => $componentReport['component']->area])</span>
                            </header>
                            <div class="sge-component-result">
                                <div><strong>{{ __('Média') }}</strong><span>{{ $componentReport['average']['complete'] ? __('Completa') : $componentReport['average']['completed_assessments'].__(' de ').$componentReport['average']['total_assessments'].__(' lançada(s)') }}</span></div>
                                <div class="sge-grade-pills"><span>{{ $scoreLabel($componentReport['average']['value'], $period->ends_at ?? $period->starts_at) }}</span></div>
                            </div>
                            @if($componentReport['convalidation'])
                                <div class="sge-component-result">
                                    <div><strong>{{ __('Convalidação') }}</strong><span>{{ $componentReport['convalidation']->source_school ?: __('Resultado externo') }}</span></div>
                                    <div class="sge-grade-pills"><span>{{ $scoreLabel($componentReport['convalidation']->score, $period->ends_at ?? $period->starts_at) }}</span></div>
                                </div>
                            @endif
                            <div class="sge-component-result">
                                <div><strong>{{ __('Frequência') }}</strong><span>{{ $componentReport['attendance']['absent'] }} {{ __('falta(s),') }} {{ $componentReport['attendance']['justified'] }} {{ __('justificada(s)') }}</span></div>
                                <div class="sge-grade-pills"><span>{{ $attendanceLabel($componentReport['attendance']['percentage']) }}</span></div>
                            </div>
                            @foreach($componentReport['assessments'] as $assessment)
                                @php($result = $assessment->results->first())
                                <div class="sge-component-result">
                                    <div><strong>{{ $assessment->title }}</strong><span>{{ $assessment->is_recovery ? __('Recuperação') : __('Avaliação') }}</span></div>
                                    <div class="sge-grade-pills"><span>{{ $scoreLabel($result?->score, $period->ends_at ?? $period->starts_at) }}</span></div>
                                </div>
                            @endforeach
                        </article>
                    @empty
                        <div class="sge-empty-state"><i class="fas fa-clipboard-list" aria-hidden="true"></i><p>{{ __('Nenhum componente ativo neste período.') }}</p></div>
                    @endforelse
                </div>
            </div>
        </section>
    @endforeach
    @if(auth()->user()->canManageSchool($academicYear->school_id))
        <section id="section-origem" data-academic-panel="origem" role="tabpanel" class="card shadow sge-panel-card mb-4" aria-labelledby="convalidation-title">
            <div class="sge-panel-header">
                <div>
                    <h2 id="convalidation-title">{{ __('Notas e faltas da escola de origem') }}</h2>
                    <p>{{ __('A gestão registra os períodos cursados na escola de origem, sem alterar o diário do professor. Cada falta da origem conta uma vez. O total de aulas vem do diário da turma de destino, por período e componente.') }}</p>
                </div>
                <span class="badge badge-light">{{ $convalidations->count() }} {{ __('registro(s)') }}</span>
            </div>
            <div class="card-body">

                <a class="btn btn-primary mb-4" href="{{ route('enrollments.origin-sheet', $enrollment) }}"><i class="fas fa-file-import mr-1" aria-hidden="true"></i>{{ __('Lançar ficha da escola de origem') }}</a>

                <div class="table-responsive">
                    <x-livewire-table>
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>{{ __('Período') }}</th>
                                <th>{{ __('Componente') }}</th>
                                <th>{{ __('Média') }}</th>
                                <th>{{ __('Frequência externa') }}</th>
                                <th>{{ __('Origem') }}</th>
                                <th class="text-right">{{ __('Ações') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($convalidations as $convalidation)
                                <tr>
                                    <td>{{ $convalidation->period?->name }}</td>
                                    <td>{{ $convalidation->component?->name }}</td>
                                    <td>{{ $convalidation->score === null ? '—' : number_format((float) $convalidation->score, 1, ',', '.') }}</td>
                                    <td>
                                        @if($convalidation->attendance_lessons !== null)
                                            <span class="d-block">{{ $convalidation->attendance_lessons }} {{ __('aula(s)') }}</span>
                                        @endif
                                        @if($convalidation->attendance_absences !== null)
                                            <span class="d-block">{{ $convalidation->attendance_absences }} {{ __('falta(s)') }}</span>
                                        @endif
                                        @if($convalidation->attendance_justified_absences !== null)
                                            <span class="d-block small text-muted">{{ $convalidation->attendance_justified_absences }} {{ __('justificada(s)') }}</span>
                                        @endif
                                        @if($convalidation->attendance_lessons === null && $convalidation->attendance_absences === null && $convalidation->attendance_justified_absences === null)
                                            —
                                        @endif
                                    </td>
                                    <td>
                                        {{ $convalidation->source_school ?: '-' }}
                                        @if($convalidation->notes)<span class="d-block small text-muted">{{ $convalidation->notes }}</span>@endif
                                    </td>
                                    <td class="text-right">
                                        <a class="btn btn-sm btn-outline-primary sge-icon-action" href="{{ route('enrollments.origin-sheet', ['enrollment' => $enrollment, 'source_school' => $convalidation->source_school ?? '']) }}" title="{{ __('Editar resultado da origem') }}" aria-label="{{ __('Editar resultado da origem') }}"><i class="fas fa-pen" aria-hidden="true"></i></a>
                                        <form method="POST" action="{{ route('enrollments.convalidations.destroy', [$enrollment, $convalidation]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger sge-icon-action" type="submit" aria-label="{{ __('Remover convalidação') }}" title="{{ __('Remover convalidação') }}">
                                                <i class="fas fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted">{{ __('Nenhum resultado convalidado.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    </x-livewire-table>
                </div>
            </div>
        </section>
    @endif

    </div>
@endsection
