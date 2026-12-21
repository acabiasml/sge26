@php
    use App\Support\CurriculumCatalog;

    $enrollment = $report['enrollment'];
    $student = $report['student'];
    $academicYear = $report['academicYear'];
    $schoolClass = $report['schoolClass'];
    $periodShortLabel = fn ($period): string => preg_replace(
        ['/\bBimestre\b/iu', '/\bTrimestre\b/iu', '/\bSemestre\b/iu'],
        ['Bim.', 'Trim.', 'Sem.'],
        $period->name,
    );
    $courses = $report['courses'];
    $technicalCourses = $courses->where('stage', \App\Models\AcademicCourse::STAGE_TECHNICAL)->unique('id')->values();
    $school = $academicYear->school;
    $formatHours = fn (float|int|null $value): string => $value === null ? '-' : rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',');
    $formatHoursWithUnit = fn (float|int|null $value): string => $value === null ? '-' : $formatHours($value).' h';
    $sortText = fn (?string $value): string => mb_strtolower(\Illuminate\Support\Str::ascii((string) $value), 'UTF-8');
    $friendlyConceptRange = function ($concept): string {
        $minimum = $concept->minimum_score !== null ? rtrim(rtrim(number_format((float) $concept->minimum_score, 1, ',', '.'), '0'), ',') : null;
        $maximum = $concept->maximum_score !== null ? rtrim(rtrim(number_format((float) $concept->maximum_score, 1, ',', '.'), '0'), ',') : null;

        if ($minimum === null && $maximum === null) {
            return 'para qualquer nota';
        }

        if ($minimum === null) {
            return ($concept->maximum_inclusive ? 'até ' : 'menor que ').$maximum;
        }

        if ($maximum === null) {
            return ($concept->minimum_inclusive ? 'a partir de ' : 'maior que ').$minimum;
        }

        return ($concept->minimum_inclusive ? 'de ' : 'maior que ')
            .$minimum
            .($concept->maximum_inclusive ? ' até ' : ' até menor que ')
            .$maximum;
    };
    $scoreLabel = function ($score, $date = null) use ($academicYear, $scoreView): string {
        if ($score === null || $score === '') {
            return '-';
        }

        if ($scoreView === 'conceitos') {
            $concept = $academicYear->school?->conceptForScore((float) $score, $date);

            return $concept?->shortLabel() ?? '-';
        }

        return number_format((float) $score, 1, ',', '.');
    };
    $stageLine = $courses
        ->pluck('stage')
        ->map(fn ($stage) => \App\Models\AcademicCourse::STAGE_LABELS[$stage] ?? $stage)
        ->filter()
        ->unique()
        ->join(' / ');
    $classLine = collect([
        $schoolClass->name,
        $stageLine,
        $academicYear->referenceYearsLabel(),
    ])->filter()->unique()->join(' · ');
    $annualComponents = $report['annualComponents']
        ->sort(function (array $first, array $second) use ($courses, $sortText): int {
            $firstComponent = $first['component'];
            $secondComponent = $second['component'];
            $firstFormation = CurriculumCatalog::formationLabelForComponent($firstComponent);
            $secondFormation = CurriculumCatalog::formationLabelForComponent($secondComponent);
            $formationComparison = CurriculumCatalog::formationOrder($firstFormation) <=> CurriculumCatalog::formationOrder($secondFormation);

            if ($formationComparison !== 0) {
                return $formationComparison;
            }

            $areaComparison = strnatcasecmp(
                $sortText($firstComponent->area?->name ?? 'Área não definida'),
                $sortText($secondComponent->area?->name ?? 'Área não definida'),
            );

            if ($areaComparison !== 0) {
                return $areaComparison;
            }

            return strnatcasecmp($sortText($firstComponent->name), $sortText($secondComponent->name));
        })
        ->values();
    $groupedComponents = $annualComponents
        ->groupBy(fn (array $summary): string => CurriculumCatalog::formationLabelForComponent($summary['component']))
        ->map(fn ($formationItems, string $formation): array => [
            'formation' => $formation,
            'technical' => $formationItems->every(fn (array $summary): bool => $summary['component']->course?->stage === \App\Models\AcademicCourse::STAGE_TECHNICAL),
            'rowspan' => $formationItems->count(),
            'periods' => $formationItems
                ->flatMap(fn (array $summary) => $summary['periods']->pluck('period'))
                ->unique('id')
                ->sortBy(fn ($period): string => sprintf('%s-%010d', $period->starts_at?->format('Y-m-d') ?? '9999-12-31', $period->position))
                ->values(),
            'areas' => $formationItems
                ->groupBy(fn (array $summary): string => $summary['component']->area?->name ?? 'Área não definida')
                ->map(fn ($areaItems, string $area): array => [
                    'area' => $area,
                    'rowspan' => $areaItems->count(),
                    'items' => $areaItems->values(),
                ])
                ->values(),
        ])
        ->values();
    $plannedHoursTotal = $annualComponents->sum(fn (array $summary): float => $summary['component']->calculatedWorkloadHours($summary['component']->course ?? $courses->first()));
    $completedWorkload = app(\App\Support\AttendanceSummaryCalculator::class);
    $completedHoursTotal = $annualComponents->sum(function (array $summary) use ($completedWorkload): float {
        return $completedWorkload->completedWorkloadHours($summary['attendance']) ?? 0;
    });
    $conceptLegend = $school?->conceptsForDate($academicYear->ends_at ?? now()) ?? collect();
    $issuedAt = ($issuedDocument->issued_at ?? now('America/Cuiaba'))->timezone('America/Cuiaba');
    $issuedDate = $issuedAt->toDateString();
    $currentAcademicPeriod = $report['periods']->first(fn ($period): bool =>
        $period->academic_year_id === $academicYear->id
        && $period->starts_at
        && $period->ends_at
        && $issuedDate >= $period->starts_at->toDateString()
        && $issuedDate <= $period->ends_at->toDateString()
    );
    $finalResultCalculator = app(\App\Support\StudentFinalResultCalculator::class);
    $outcome = $finalResultCalculator->reportCardOutcome($report, $issuedDate);
    $resultLabel = $outcome['label'];
    $pendingFinalResult = $finalResultCalculator->reportCardPendingDetails($report, $issuedDate);
    $retentionDetails = $finalResultCalculator->reportCardRetentionDetails($report, $issuedDate);
@endphp

@include('reports.partials.letterhead', [
    'title' => 'Boletim escolar',
    'letterhead' => $letterhead,
    'repeatOnEveryPage' => false,
    'issuedDocument' => $issuedDocument,
    'verificationUrl' => $verificationUrl,
    'showTechnicalRegulation' => false,
])

@include('reports.partials.student-identification', [
    'student' => $student,
    'mode' => 'bulletin',
    'enrollmentDate' => $enrollment->enrolled_at?->format('d/m/Y'),
    'academicYear' => $academicYear,
    'schoolClass' => $schoolClass,
    'courses' => $courses,
])

@forelse($groupedComponents as $formationGroup)
    @php
        $formationPeriods = $formationGroup['periods'];
        $itineraryNames = $formationGroup['areas']
            ->flatMap(fn (array $areaGroup) => $areaGroup['items'])
            ->map(fn (array $summary): string => CurriculumCatalog::areaLabelForComponent(
                $summary['component']->course ?? $courses->first(),
                $summary['component']->area,
            ))
            ->filter()
            ->unique()
            ->join(' / ');
        $itineraryAreas = $formationGroup['areas']->flatMap(fn (array $group) => $group['items'])
            ->map(fn (array $summary) => $summary['component']->area)->filter()->unique('id');
    @endphp
    @if($formationGroup['formation'] === CurriculumCatalog::FORMATION_ITINERARY && $technicalCourses->isNotEmpty())
        @include('reports.partials.technical-course-regulations', ['technicalCourses' => $technicalCourses])
    @endif
    <table @class(['report-table', 'technical-table' => $formationGroup['technical']])>
        <thead>
            <tr>
                <th colspan="2" rowspan="2">
                    {{ mb_strtoupper($formationGroup['formation'], 'UTF-8') }}
                    @if($formationGroup['formation'] === CurriculumCatalog::FORMATION_ITINERARY && $itineraryNames)
                        @forelse($itineraryAreas as $itineraryArea)
                            <span class="formation-area-label">@include('partials.knowledge-area-label', ['labelArea' => $itineraryArea, 'labelName' => mb_strtoupper($itineraryArea->name, 'UTF-8')])</span>
                        @empty
                            <span class="formation-area-label">{{ mb_strtoupper($itineraryNames, 'UTF-8') }}</span>
                        @endforelse
                    @endif
                </th>
                @foreach($formationPeriods as $period)
                    <th colspan="2">{{ $periodShortLabel($period) }}</th>
                @endforeach
                <th rowspan="2">MF</th>
                <th rowspan="2">TF</th>
                <th rowspan="2">CHP (h)</th>
                <th rowspan="2">CHC (h)</th>
            </tr>
            <tr>
                @foreach($formationPeriods as $period)
                    <th>N</th>
                    <th>F</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($formationGroup['areas'] as $areaGroup)
                @foreach($areaGroup['items'] as $summary)
                    @php
                        $component = $summary['component'];
                        $course = $component->course ?? $courses->first();
                        $plannedHours = $component->calculatedWorkloadHours($course);
                        $completedHours = $completedWorkload->completedWorkloadHours($summary['attendance']);
                    @endphp
                    <tr>
                        @if($formationGroup['formation'] !== CurriculumCatalog::FORMATION_ITINERARY && $loop->first)
                            <td class="area-cell" rowspan="{{ $areaGroup['rowspan'] }}">@include('partials.knowledge-area-label', ['labelCourse' => $component->course, 'labelArea' => $component->area, 'labelName' => $areaGroup['area']])</td>
                        @endif
                        <td class="component-cell" @if($formationGroup['formation'] === CurriculumCatalog::FORMATION_ITINERARY) colspan="2" @endif>{{ $component->name }}</td>
                        @foreach($formationPeriods as $period)
                            @php
                                $periodComponent = $summary['periods']->first(fn (array $item): bool => $item['component']->id === $component->id && $period->is($item['period'] ?? $period));
                                $periodDate = $period->ends_at ?? $period->starts_at;
                            @endphp
                            <td class="center">{{ $periodComponent ? $scoreLabel($periodComponent['average']['value'], $periodDate) : '-' }}</td>
                            <td class="center">{{ $periodComponent ? (int) ($periodComponent['attendance']['absent'] ?? 0) : '-' }}</td>
                        @endforeach
                        <td class="center"><strong>{{ $scoreLabel(\App\Support\ComponentApprovalCriteria::finalAverage($summary), $academicYear->ends_at) }}</strong></td>
                        <td class="center">{{ (int) ($summary['attendance']['absent'] ?? 0) }}</td>
                        <td class="center">{{ $formatHours($plannedHours) }}</td>
                        <td class="center">{{ $formatHours($completedHours) }}</td>
                    </tr>
                @endforeach
            @endforeach
            @if($formationGroup['formation'] === CurriculumCatalog::FORMATION_FGB)
                <tr>
                    <td colspan="2"><strong>Comportamento</strong></td>
                    @foreach($formationPeriods as $period)
                        @php
                            $periodReport = $report['periodReports']->first(fn (array $item): bool => $period->is($item['period']));
                            $periodDate = $period->ends_at ?? $period->starts_at;
                        @endphp
                        <td class="center">{{ ($periodReport['behavior'] ?? null)?->formattedScore() ?? '-' }}</td>
                        <td class="center">-</td>
                    @endforeach
                    <td class="center">-</td>
                    <td class="center">-</td>
                    <td class="center">-</td>
                    <td class="center">-</td>
                </tr>
            @endif
        </tbody>
    </table>
@empty
    <table class="report-table">
        <tr><td class="center">Nenhum componente no boletim.</td></tr>
    </table>
@endforelse

<section class="report-conclusion">
<table class="report-summary-table" data-pdf-content="{{ $reportDocumentKey ?? 0 }}">
    <tr>
        <td class="summary-label">Dias letivos</td>
        <td>{{ $academicYear->schoolDayCount() }}</td>
        <td class="summary-label">Frequência anual efetiva</td>
        <td>{{ $report['annualAttendance']['percentage'] !== null ? number_format((float) $report['annualAttendance']['percentage'], 1, ',', '.').'%' : '-' }}</td>
    </tr>
    <tr>
        <td colspan="2"><strong>Total de faltas justificadas (Atestados Médicos):</strong> {{ (int) ($report['annualAttendance']['justified'] ?? 0) }}</td>
        <td colspan="2"><strong>Período letivo:</strong> {{ $currentAcademicPeriod ? 'Em andamento: '.$currentAcademicPeriod->name : 'Nenhum período em andamento' }}</td>
    </tr>
    <tr>
        <td class="summary-label">Carga horária prevista</td>
        <td>{{ $formatHoursWithUnit($plannedHoursTotal) }}</td>
        <td class="summary-label">Carga horária cumprida</td>
        <td>{{ $formatHoursWithUnit($completedHoursTotal) }}</td>
    </tr>
    <tr>
        <td class="summary-label">Situação da matrícula</td>
        <td>{{ $enrollment->statusLabel() }}</td>
        @if ($resultLabel !== null)
            <td class="summary-label">Resultado final</td>
            <td>{{ $resultLabel }}</td>
        @else
            <td colspan="2"></td>
        @endif
    </tr>
    @if($outcome['dependencies'])
        <tr>
            <td class="summary-label">{{ __('Componentes em progressão parcial') }}</td>
            <td colspan="3">{{ implode(', ', $outcome['dependencies']) }}</td>
        </tr>
    @endif
    @if($retentionDetails)
        <tr class="retention-result-details">
            <td class="summary-label">Motivo da reprovação</td>
            <td colspan="3">
                <strong>{{ $retentionDetails['label'] }}</strong>
                <ul class="mb-0">
                    @if($retentionDetails['by_points'])
                        <li>Nota abaixo do mínimo em: {{ collect($retentionDetails['failed_components'])->pluck('name')->join(', ') }}.</li>
                    @endif
                    @if($retentionDetails['by_attendance'])
                        <li>Frequência anual: {{ number_format($retentionDetails['attendance_percentage'], 1, ',', '.') }}% (mínimo {{ number_format($retentionDetails['minimum_attendance_percentage'], 1, ',', '.') }}%).</li>
                    @endif
                </ul>
            </td>
        </tr>
    @endif
    @if($pendingFinalResult['groups'] || $pendingFinalResult['missing_attendance'] || $pendingFinalResult['missing_dependency_limit'])
        <tr class="pending-result-details">
            <td colspan="4">
                <strong>{{ __('Pendências que mantêm o resultado em apuração') }}</strong>
                <ul>
                    @foreach($pendingFinalResult['groups'] as $pendingGroup)
                        @php($periodGroups = collect($pendingGroup['periods'])->groupBy(fn (array $period): string => $period['completed_assessments'].'/'.$period['total_assessments'])->values())
                        @php($pendingComponentLabel = count($pendingGroup['components']) > 5
                            ? __(':count componentes curriculares (consulte a tabela)', ['count' => count($pendingGroup['components'])])
                            : implode(', ', $pendingGroup['components']))
                        <li>
                            <strong>{{ $pendingComponentLabel }}</strong>:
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
            </td>
        </tr>
    @endif
</table>

<table class="legend-table">
    <tr>
        <th>Legenda</th>
        <td>N (nota) · F (falta) · MF (média final) · TF (total de faltas) · CHP (carga horária prevista) · CHC (carga horária cursada).</td>
    </tr>
    @if($conceptLegend->isNotEmpty())
        <tr>
            <th>Conceitos</th>
            <td>
            @foreach($conceptLegend as $concept)
                <span>{{ $concept->shortLabel() }} = {{ $concept->name }} ({{ $friendlyConceptRange($concept) }})</span>
            @endforeach
            </td>
        </tr>
    @endif
</table>

<table class="signatures{{ $annualComponents->count() <= 18 ? ' spacious' : '' }}" data-pdf-signatures="{{ $reportDocumentKey ?? 0 }}">
    <tr>
        @include('reports.partials.signature-staff', ['school' => $academicYear->school, 'signatureType' => 'secretarial', 'signatureDate' => $issuedDocument->issued_at ?? now()])
    </tr>
</table>
</section>
