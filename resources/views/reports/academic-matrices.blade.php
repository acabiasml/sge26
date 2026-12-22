<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 portrait; margin: 24px 24px 108px; }
        body { font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; color: #1f1713; font-size: 11px; line-height: 1.18; }
        @include('reports.partials.letterhead-styles')
        .letterhead { margin-bottom: 7px; padding-bottom: 5px; }
        .document-title { font-size: 11.6px; margin-top: 4px; text-transform: uppercase; }
        .matrix-title {
            border: .8px solid #2f241f;
            text-align: center;
            font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            padding: 3px 5px;
        }
        .matrix-subtitle { text-align: center; font-size: 11px; color: #534741; margin: 4px 0 5px; }
        table { width: 100%; border-collapse: collapse; }
        .matrix-table { border: .8px solid #2f241f; table-layout: fixed; }
        .document-footer { bottom: -86px !important; }
        .document-footer-text { width: 72%; }
        .document-footer-qr, .document-footer-balance { width: 14%; }
        .document-footer-contact, .document-footer-authentication, .document-footer-issuance { white-space: normal; }
        .matrix-table th {
            background: #ece8e4;
            color: #1f1713;
            border: .6px solid #2f241f;
            padding: 2.6px 3.2px;
            text-align: center;
            vertical-align: middle;
            font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif;
            font-weight: 600;
        }
        .matrix-table td { border: .5px solid #2f241f; padding: 2.6px 3.2px; vertical-align: middle; }
        .formation-heading { page-break-after: avoid; }
        .formation-heading td { background: #e3dfdc; font-weight: 600; text-transform: uppercase; }
        .matrix-table .area-cell { vertical-align: top; text-align: center; background: #f5f2ef; font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; font-size: 11px; word-wrap: break-word; }
        .area-cell .sge-area-subtitle { margin-top: 2px; word-wrap: break-word; }
        .area-label-continuation { page-break-before: avoid; }
        .area-authorization { margin: 4px 0; color: #534741; }
        .matrix-table .area-cell.area-continued { border-top: 0; }
        .matrix-table .area-cell.area-continues { border-bottom: 0; }
        .component-cell { font-size: 11px; }
        .center-cell { text-align: center; width: auto; }
        .matrix-table .subtotal-row th, .subtotal-row td { font-weight: 600; background: #f5f2ef; }
        .matrix-table .subtotal-row th { text-align: left; }
        .total-row td { font-weight: 600; background: #eee5df; text-transform: uppercase; }
        .annual-cell { white-space: nowrap; }
        .matrix-legend { margin: 5px 0; }
        .signature-block { page-break-inside: avoid; width: 38%; margin-left: auto; margin-top: 14px; text-align: center; font-size: 11px; }
        .signature-space { height: 62pt; }
        .signature-line { border-top: .8px solid #6B3D2E; padding-top: 5px; font-weight: 600; }
        .signature-role { display: block; font-weight: 400; margin-top: 2px; }
    </style>
</head>
<body>
@php
    $authorization = app(\App\Support\TechnicalProgramAuthorization::class);
    $printedCourses = $matrixGroups->pluck('courses')->collapse()
        ->concat($matrixGroups->pluck('itineraries')->collapse()->pluck('offer'))->unique('id');
    $courseNames = $printedCourses->mapWithKeys(fn ($course) => [
        $course->id => $course->stage === \App\Models\AcademicCourse::STAGE_TECHNICAL
            ? ($course->technicalProgram?->name ?? $course->name) : $course->name,
    ]);
    $repeatedNames = $courseNames->countBy()->filter(fn ($count) => $count > 1);
    $lessonDurations = $printedCourses->groupBy('class_hour_minutes')->sortKeys();
@endphp
    @forelse ($matrixGroups as $matrixGroup)
        <section class="matrix-page">
            @php
                $areaAuthorizations = [];
                $matrixLetterhead = isset($letterhead['school']) ? \App\Support\PdfLetterhead::make($letterhead['school'], $matrixGroup['stage']) : $letterhead;
            @endphp
            @include('reports.partials.letterhead', [
                'title' => 'Matriz curricular - '.$academicYear->name,
                'letterhead' => $matrixLetterhead,
                'issuedDocument' => $issuedDocument,
                'verificationUrl' => $verificationUrl,
                'repeatOnEveryPage' => false,
            ])

            <div class="matrix-title">{{ $matrixGroup['title'] }}</div>
            @if ($loop->first)
                <div class="matrix-subtitle">
                    Ano letivo {{ $academicYear->referenceYearsLabel() }}
                    @if ($lessonDurations->count() === 1)
                        · Hora-aula de {{ $lessonDurations->keys()->first() }} minutos
                    @endif
                </div>
                @if ($lessonDurations->count() > 1)
                    <div class="matrix-subtitle">
                        <strong>Duração da hora-aula</strong>
                        @foreach ($lessonDurations as $minutes => $durationCourses)
                            · {{ $minutes }} min ({{ $durationCourses->map(fn ($course) => $courseNames[$course->id]
                                .($repeatedNames->has($courseNames[$course->id])
                                    ? ' — '.collect([$course->stageLabel(), $course->modalityLabel()])->filter()->join(' · ') : ''))->join(', ') }})
                        @endforeach
                    </div>
                @endif
            @endif

            <table class="matrix-table">
                <thead>
                    <tr>
                        <th rowspan="2" style="width: 24%">Área</th>
                        <th rowspan="2" style="width: 36%">Componente curricular</th>
                        @foreach ($matrixGroup['courses'] as $course)
                            <th colspan="2" scope="colgroup" style="width: {{ 40 / $matrixGroup['courses']->count() }}%">
                                {{ $course->name }}
                                @if($matrixGroup['show_modalities'] && $course->modalityLabel())
                                    <br>{{ $course->modalityLabel() }}
                                @endif
                            </th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($matrixGroup['courses'] as $course)
                            <th scope="col">CHS</th>
                            <th scope="col">CHA (h)</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($matrixGroup['rows'] as $formationGroup)
                        <tr class="formation-heading"><td colspan="{{ 2 + 2 * $matrixGroup['courses']->count() }}">{{ $formationGroup['formation'] }}</td></tr>
                        @foreach ($formationGroup['areas'] as $areaGroup)
                            @php
                                $area = $areaGroup['model'];
                                $inlineAuthorization = in_array($formationGroup['formation'], [\App\Support\CurriculumCatalog::FORMATION_ITINERARY, 'Formação Técnica Profissional'], true);
                                if ($area && ! $inlineAuthorization) {
                                    $areaAuthorizations[$areaGroup['area']] ??= $authorization->forArea($area, $academicYear->school_id, $areaGroup['course']);
                                }
                                // A célula do rótulo ocupa poucas linhas para permitir a paginação do restante da área.
                                $labelRows = min($areaGroup['components']->count(), $inlineAuthorization ? 4 : 2);
                            @endphp
                            @foreach ($areaGroup['components'] as $component)
                                <tr @class(['area-label-continuation' => ! $loop->first && $loop->iteration <= $labelRows])>
                                    @if ($loop->first)
                                        <td rowspan="{{ $labelRows }}" @class(['area-cell', 'area-continues' => $labelRows < $loop->count])>
                                            @if ($inlineAuthorization)
                                                @include('partials.knowledge-area-label', ['labelName' => $areaGroup['area'], 'labelArea' => $area, 'labelCourse' => $areaGroup['course']])
                                            @else
                                                {{ $areaGroup['area'] }}
                                            @endif
                                        </td>
                                    @elseif ($loop->iteration > $labelRows)
                                        <td @class(['area-cell', 'area-continued', 'area-continues' => ! $loop->last])></td>
                                    @endif
                                    <td class="component-cell">{{ $component['component'] }}</td>
                                    @foreach ($matrixGroup['courses'] as $course)
                                        @php($load = $component['loads'][$course->id] ?? null)
                                        <td class="center-cell">{{ $load['weekly'] ?? '—' }}</td>
                                        <td class="center-cell annual-cell">{{ $load ? number_format($load['annual_hours'], 2, ',', '.') : '—' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endforeach
                        <tr class="subtotal-row">
                            <th scope="row" colspan="2">{{ __('Subtotal') }} · {{ $formationGroup['formation'] }}</th>
                            @foreach ($matrixGroup['courses'] as $course)
                                @php($load = $formationGroup['subtotals'][$course->id])
                                <td class="center-cell">{{ $load['weekly'] }}</td>
                                <td class="center-cell annual-cell">{{ number_format($load['annual_hours'], 2, ',', '.') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    <tr class="total-row">
                        <td colspan="2">{{ $matrixGroup['itineraries']->isEmpty() ? 'Total geral' : 'Total da matriz' }}</td>
                        @foreach ($matrixGroup['courses'] as $course)
                            @php($load = $matrixGroup['totals'][$course->id])
                            <td class="center-cell">{{ $load['weekly'] }}</td>
                            <td class="center-cell annual-cell">{{ number_format($load['annual_hours'], 2, ',', '.') }}</td>
                        @endforeach
                    </tr>
                </tbody>
            </table>

            @foreach (array_filter($areaAuthorizations) as $areaName => $reference)
                <p class="area-authorization"><strong>{{ $areaName }}</strong> · {{ $reference }}</p>
            @endforeach

            @foreach($matrixGroup['itineraries'] as $itinerary)
                @php($offer = $itinerary['offer'])
                <h3>{{ $itinerary['course']->name }} — Itinerário: {{ $offer->technicalProgram?->name ?? $offer->name }}</h3>
                @if($reference = $offer->technicalProgram?->authorizationReference())
                    <p class="area-authorization">{{ $reference }}</p>
                @endif
                <table class="matrix-table">
                    <thead>
                        <tr><th style="width: 45%">Componente</th><th style="width: 25%">Módulo / período</th><th>CHS</th><th>CHA (h)</th></tr>
                    </thead>
                    <tbody>
                        @foreach($itinerary['components'] as $component)
                            <tr>
                                <td>{{ $component['model']->name }}</td>
                                <td>{{ $component['model']->endsPeriod?->name ?: $component['model']->startsPeriod?->name }}</td>
                                <td class="center-cell">{{ $component['load']['weekly'] }}</td>
                                <td class="center-cell annual-cell">{{ number_format($component['load']['annual_hours'], 2, ',', '.') }}</td>
                            </tr>
                        @endforeach
                        <tr class="subtotal-row">
                            <th colspan="2" scope="row">Subtotal do Itinerário Formativo neste ano</th>
                            <td class="center-cell">{{ $itinerary['subtotal']['weekly'] }}</td>
                            <td class="center-cell annual-cell">{{ number_format($itinerary['subtotal']['annual_hours'], 2, ',', '.') }}</td>
                        </tr>
                        <tr class="total-row">
                            <td colspan="2">Total geral da matriz com este itinerário</td>
                            <td class="center-cell">—</td>
                            <td class="center-cell annual-cell">{{ number_format($itinerary['annual_hours'], 2, ',', '.') }}</td>
                        </tr>
                    </tbody>
                </table>
            @endforeach

            @if ($loop->last)
                <p class="matrix-legend">
                    <strong>CHS</strong> — Carga horária semanal (aulas por semana) ·
                    <strong>CHA</strong> — Carga horária anual (horas-relógio)
                </p>
            @endif

            <div class="signature-block">
                <div class="signature-date">
                    {{ $academicYear->school?->city ?: 'Poxoréu' }}{{ $academicYear->school?->state ? '-'.$academicYear->school->state : '-MT' }},
                    {{ $signatureDate?->format('d/m/Y') }}.
                </div>
                <div class="signature-space" aria-hidden="true"></div>
                <div class="signature-line">
                    {{ $directorName ?: 'Direção escolar' }}
                    @if ($directorName)
                        <span class="signature-role">Direção escolar</span>
                    @endif
                </div>
            </div>
        </section>
        @if (! $loop->last)
            <div style="page-break-after: always;"></div>
        @endif
    @empty
        @include('reports.partials.letterhead', [
            'title' => 'Matrizes curriculares - '.$academicYear->name,
            'letterhead' => $letterhead,
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => $verificationUrl,
            'repeatOnEveryPage' => false,
        ])
        <p>Nenhuma matriz cadastrada para este ano letivo.</p>
    @endforelse

    @include('reports.partials.document-footer', ['issuedDocument' => $issuedDocument])
</body>
</html>
