<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 landscape; margin: 20px 24px 94px; }
        body { font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; color: #2f241f; font-size: 11px; line-height: 1.14; }
        @include('reports.partials.letterhead-styles')
        .document-footer { bottom: -72px !important; }
        .document-footer-qr { height: 58px; }
        .document-footer-qr img { width: 58px; height: 58px; }
        .letterhead { margin-bottom: 4px; padding-bottom: 4px; }
        .letterhead-line { line-height: 1.08; margin-top: 0; }
        .document-title { font-size: 12px; margin-top: 4px; text-transform: uppercase; }
        .document-meta { font-size: 11px; }
        table { width: 100%; border-collapse: collapse; }
        .calendar-wrap { border: 1px solid #6B3D2E; padding: 2px; }
        .calendar { table-layout: fixed; }
        .calendar th { background: #e0eaf4; color: #172c45; border: .45px solid #8b9db4; padding: 2px 1px; text-align: center; }
        .calendar td { border: .45px solid #b99686; padding: 0 1px; text-align: center; line-height: 1; font-weight: 600; }
        .calendar .month { text-align: left; font-weight: 600; width: {{ $academicYear->starts_at->year === $academicYear->ends_at->year ? 6 : 10 }}%; white-space: nowrap; padding-left: 3px; padding-right: 3px; }
        .calendar td.month { background: #fffaf1; color: #6B3D2E; }
        .school-day { background: #d8edcc; color: #11270b; }
        .weekend { background: #ffffff; color: #1f1b18; }
        .calendar .weekend { white-space: nowrap; }
        .weekend-annotation { font-size: .72em; line-height: .8; vertical-align: super; }
        .weekend-annotation.compound { font-size: .62em; }
        .holiday { background: #b43631; color: #ffffff; }
        .vacation { background: #8b2e5d; color: #ffffff; }
        .recess { background: #775010; color: #ffffff; }
        .training { background: #155b82; color: #ffffff; }
        .council { background: #743e83; color: #ffffff; }
        .parent-meeting { background: #155f57; color: #ffffff; }
        .memory { background: #3f4c83; color: #ffffff; }
        .other { background: #e6dccf; color: #2f241f; }
        .empty { background: #f4eee8; color: #534741; }
        .period-color-1 { background: #7FB069; color: #11270b; }
        .period-color-2 { background: #79B8CE; color: #14333f; }
        .period-color-3 { background: #F1C64E; color: #2f241f; }
        .period-color-4 { background: #B8A2E3; color: #24183e; }
        .period-color-5 { background: #E79B63; color: #2f160a; }
        .period-color-6 { background: #80C8BC; color: #10342f; }
        .period-color-7 { background: #E2A0B8; color: #3a1825; }
        .period-color-8 { background: #BFA88F; color: #2f241f; }
        .summary { margin-top: 4px; table-layout: fixed; font-size: 11px; line-height: 1.05; }
        .summary td { vertical-align: top; }
        .summary table { table-layout: fixed; }
        .panel { border: .6px solid #d8c8bf; padding: 4px; }
        .panel-title { color: #6B3D2E; font-weight: 600; text-transform: uppercase; font-size: 11px; margin-bottom: 2px; }
        .legend { width: 43%; }
        .legend-table td { padding: 0 2px; border-bottom: .4px solid #eadfd8; }
        .legend-table .meeting-label { white-space: nowrap; }
        .legend .code { width: 7%; font-weight: 600; text-align: center; border: .45px solid #b99686; }
        .summary-note { margin-top: 3px; }
        .special-dates { margin-top: 4px; table-layout: fixed; border: .6px solid #d8c8bf; line-height: 1.05; }
        .special-dates th { padding: 2px 4px; text-align: left; background: #fffaf1; }
        .special-dates td { padding: .4px 3px; border-bottom: .4px solid #eadfd8; vertical-align: top; }
        .special-dates .date { font-weight: 600; color: #6B3D2E; }
        .special-dates td.special-date-label { word-wrap: break-word; border-left: .4px solid #eadfd8; }
        .special-dates span.special-date-label { display: inline-block; color: #6B3D2E; font-weight: 600; white-space: nowrap; }
        .meta { width: 36%; padding-left: 6px; color: #534741; }
        .meta .period-name { width: 32%; }
        .meta .period-dates { width: 28%; }
        .meta .period-count { text-align: center; }
        .special-dates .date, .meta .period-dates, .meta .period-count, .signature-date { white-space: nowrap; }
        .meta table td, .meta table th { padding: 1px 2px; border-bottom: .4px solid #eadfd8; }
        .signature { text-align: center; }
        .signature-line { border-top: .7px solid #6B3D2E; margin: 0 14px; padding-top: 4px; font-weight: 600; }
        .signature-space { height: 16mm; }
        .signature-date { margin-bottom: 4px; }
        .signature .role { display: block; font-weight: 400; margin-top: 2px; }
    </style>
</head>
<body>
    @php
        $school = $academicYear->school;
        $dateSections = [
            'councils' => 'Conselhos de classe',
            'parent_meetings' => 'Reuniões de pais e mestres',
        ];
        $shortLegendLabels = [
            'IP' => 'Início do período', 'TP' => 'Fim do período', 'M' => 'Memória',
        ];
        $legendColors = [
            '*' => 'school-day', 'S' => 'weekend', 'D' => 'weekend', 'F' => 'holiday', 'FF' => 'vacation',
            'RE' => 'recess', 'EP' => 'training', 'CC' => 'council', 'RP' => 'parent-meeting',
            'M' => 'memory', 'O' => 'other', '' => 'empty',
        ];
    @endphp

    @include('reports.partials.letterhead', [
        'title' => 'Calendário escolar '.$calendarYearLabel.' - '.$academicYear->name,
        'letterhead' => $letterhead,
        'issuedDocument' => $issuedDocument,
        'verificationUrl' => $verificationUrl,
        'repeatOnEveryPage' => false,
    ])

    <div class="calendar-wrap">
        <table class="calendar">
            <thead>
                <tr>
                    <th class="month">Mês</th>
                    @for ($day = 1; $day <= 31; $day++)
                        <th class="day-number">{{ $day }}</th>
                    @endfor
                </tr>
            </thead>
            <tbody>
                @foreach ($calendar as $month)
                    <tr>
                        <td class="month">{{ $month['name'] }}</td>
                        @foreach ($month['days'] as $cell)
                            <td class="{{ $cell['class'] }}">
                                @isset($cell['weekend_code'])
                                    {{ $cell['weekend_code'] }}@if ($cell['code'] !== '')<sup class="weekend-annotation{{ empty($cell['event_code']) ? '' : ' compound' }}">{{ $cell['code'] }}@if (! empty($cell['event_code'])) {{ $cell['event_code'] }}@endif</sup>@endif
                                @else
                                    {{ $cell['code'] }}@if (! empty($cell['event_code']))<br>{{ $cell['event_code'] }}@endif
                                @endisset
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <table class="special-dates">
        <tbody>
            <tr><th colspan="{{ $dateColumns }}" class="panel-title">Datas especiais do calendário</th></tr>
            @forelse (array_chunk($specialDates['general'], $dateColumns) as $dateRow)
                <tr>
                    @foreach ($dateRow as $specialDate)
                        <td class="special-date-label"><strong class="date">{{ $specialDate['date'] }}</strong> {{ $specialDate['description'] }}</td>
                    @endforeach
                    @if (count($dateRow) < $dateColumns)
                        <td colspan="{{ $dateColumns - count($dateRow) }}"></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $dateColumns }}">Nenhuma data cadastrada.</td></tr>
            @endforelse
            @foreach ($dateSections as $section => $heading)
                <tr>
                    <th class="panel-title" scope="row">{{ $heading }}</th>
                    <td colspan="{{ $dateColumns - 1 }}">
                        @forelse ($specialDates[$section] as $specialDate)
                            <span class="special-date-label">{{ $specialDate['date'] }}</span>@unless ($loop->last) · @endunless
                        @empty
                            Nenhuma data cadastrada.
                        @endforelse
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary">
        <tr>
            <td class="legend">
                <div class="panel">
                    <div class="panel-title">Legenda</div>
                    <table class="legend-table">
                        @foreach (array_chunk(array_diff_key($legend, ['RP' => true]), 3, true) as $legendChunk)
                            <tr>
                                @foreach ($legendChunk as $code => $label)
                                    <td class="code {{ $legendColors[$code] ?? '' }}">{{ $code }}</td>
                                    <td>{{ $shortLegendLabels[$code] ?? $label }}</td>
                                @endforeach
                                @if (count($legendChunk) < 3)
                                    <td colspan="{{ (3 - count($legendChunk)) * 2 }}"></td>
                                @endif
                            </tr>
                        @endforeach
                        @if (isset($legend['RP']))
                            <tr>
                                <td class="code {{ $legendColors['RP'] }}">RP</td>
                                <td class="meeting-label" colspan="5">{{ $legend['RP'] }}</td>
                            </tr>
                        @endif
                    </table>
                    @if (isset($legend['*']) || $periodSummary)
                        <div class="summary-note">
                            @if (isset($legend['*'])) O * marca dia letivo também junto às siglas. @endif
                            @if ($periodSummary) Cores dos períodos no quadro ao lado. @endif
                        </div>
                    @endif
                </div>
            </td>
            <td class="meta">
                <div class="panel">
                    <div class="panel-title">Períodos · {{ trans_choice(':count dia letivo|:count dias letivos', $schoolDays) }} · {{ trans_choice(':count semana letiva|:count semanas letivas', $schoolWeeks) }}</div>
                    <table>
                        @if ($periodSummary)
                            <tr>
                                <th class="period-name" scope="col">Período</th>
                                <th class="period-dates" scope="col">Datas</th>
                                <th class="period-count" scope="col">Dias</th>
                                <th class="period-count" scope="col">Semanas</th>
                            </tr>
                        @endif
                        @forelse ($periodSummary as $period)
                            <tr>
                                <td class="period-name {{ $period['color_class'] }}"><strong>{{ $period['name'] }}</strong></td>
                                <td class="period-dates">{{ $period['dates'] }}</td>
                                <td class="period-count">{{ $period['school_days'] }}</td>
                                <td class="period-count">{{ $period['school_weeks'] }}</td>
                            </tr>
                        @empty
                            <tr><td>Nenhum período cadastrado.</td></tr>
                        @endforelse
                    </table>
                    <div class="summary-note">Semanas de segunda a domingo com dia letivo, contadas uma vez no total.</div>
                </div>
            </td>
            <td>
                <div class="signature">
                    <div class="signature-date">
                        {{ $school?->city ?: 'Jarudore' }}{{ $school?->state ? '-'.$school->state : '' }},
                        {{ $signatureDate?->format('d/m/Y') }}.
                    </div>
                    <div class="signature-space"></div>
                    <div class="signature-line">
                        {{ $directorName ?: 'Direção escolar' }}
                        @if ($directorName)
                            <span class="role">Direção escolar</span>
                        @endif
                    </div>
                </div>
            </td>
        </tr>
    </table>

    @include('reports.partials.document-footer', ['issuedDocument' => $issuedDocument])
</body>
</html>
