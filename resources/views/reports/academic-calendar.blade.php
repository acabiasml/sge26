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
        .calendar th { background: #6B3D2E; color: #fff; border: .45px solid #6B3D2E; padding: 2px 1px; text-align: center; }
        .calendar td { border: .45px solid #b99686; padding: 0 1px; text-align: center; line-height: 1; font-weight: 600; }
        .calendar .month { text-align: left; font-weight: 600; color: #6B3D2E; width: 9%; white-space: nowrap; background: #fffaf1; padding-left: 4px; }
        .calendar .day-number { width: 2.9%; }
        .calendar .school-day { background: #7FB069; color: #11270b; }
        .calendar .weekend { background: #ffffff; color: #1f1b18; }
        .calendar .holiday { background: #D94B43; color: #ffffff; }
        .calendar .recess { background: #7B4A3A; color: #ffffff; }
        .calendar .training { background: #3D8DB8; color: #ffffff; }
        .calendar .period-start { background: #F1C64E; color: #2f241f; }
        .calendar .period-end { background: #DB6B30; color: #ffffff; }
        .calendar .no-class { background: #9257B5; color: #ffffff; }
        .calendar .other { background: #e6dccf; color: #2f241f; }
        .calendar .empty { background: #f4eee8; color: #b6a79f; }
        .calendar td.period-color-1, .period-color-1 { background: #7FB069; color: #11270b; }
        .calendar td.period-color-2, .period-color-2 { background: #79B8CE; color: #14333f; }
        .calendar td.period-color-3, .period-color-3 { background: #F1C64E; color: #2f241f; }
        .calendar td.period-color-4, .period-color-4 { background: #B8A2E3; color: #24183e; }
        .calendar td.period-color-5, .period-color-5 { background: #E79B63; color: #2f160a; }
        .calendar td.period-color-6, .period-color-6 { background: #80C8BC; color: #10342f; }
        .calendar td.period-color-7, .period-color-7 { background: #E2A0B8; color: #3a1825; }
        .calendar td.period-color-8, .period-color-8 { background: #BFA88F; color: #2f241f; }
        .summary { margin-top: 4px; table-layout: fixed; font-size: 11px; line-height: 1.05; }
        .summary td { vertical-align: top; }
        .summary table { table-layout: fixed; }
        .panel { border: .6px solid #d8c8bf; padding: 4px; }
        .panel-title { color: #6B3D2E; font-weight: 600; text-transform: uppercase; font-size: 11px; margin-bottom: 2px; }
        .legend { width: 42%; }
        .legend-table td { padding: 0 2px; border-bottom: .4px solid #eadfd8; }
        .legend .code { width: 5%; font-weight: 600; color: #6B3D2E; text-align: center; }
        .special-dates { margin-top: 4px; table-layout: fixed; border: .6px solid #d8c8bf; line-height: 1.05; }
        .special-dates th { padding: 2px 4px; text-align: left; background: #fffaf1; }
        .special-dates td { padding: .4px 3px; border-bottom: .4px solid #eadfd8; vertical-align: top; }
        .special-dates .date { font-weight: 600; color: #6B3D2E; }
        .special-date-label { word-wrap: break-word; border-left: .4px solid #eadfd8; }
        .meta { width: 35%; padding-left: 6px; color: #534741; }
        .meta .period-name { width: 27%; }
        .meta .period-dates { width: 52%; }
        .special-dates .date, .meta .period-dates, .meta .school-days, .signature-date { white-space: nowrap; }
        .meta table td { padding: 1px 2px; border-bottom: .4px solid #eadfd8; }
        .signature { text-align: center; }
        .signature-line { border-top: .7px solid #6B3D2E; margin: 0 14px; padding-top: 4px; font-weight: 600; }
        .signature-space { height: 10mm; }
        .signature-date { margin-bottom: 4px; }
        .signature .role { display: block; font-weight: 400; margin-top: 2px; }
    </style>
</head>
<body>
    @php($school = $academicYear->school)
    @php($dateColumns = 3)
    @php($compactLegend = array_replace($legend, ['IP' => 'Início de período', 'TP' => 'Fim de período', 'M' => 'Memória', 'RE' => 'Recesso']))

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
                            <td class="{{ $cell['class'] }}">{{ $cell['code'] }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <table class="special-dates">
        <thead>
            <tr><th colspan="{{ $dateColumns }}" class="panel-title">Datas especiais do calendário</th></tr>
        </thead>
        <tbody>
            @forelse (array_chunk($specialDates, $dateColumns) as $dateRow)
                <tr>
                    @foreach ($dateRow as $specialDate)
                        <td class="special-date-label"><strong class="date">{{ $specialDate['date'] }}</strong> {{ $specialDate['description'] }}</td>
                    @endforeach
                    @if (count($dateRow) < $dateColumns)
                        <td colspan="{{ $dateColumns - count($dateRow) }}"></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $dateColumns }}">Nenhuma data especial cadastrada.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="summary">
        <tr>
            <td class="legend">
                <div class="panel">
                    <div class="panel-title">Legenda</div>
                    <table class="legend-table">
                        @foreach (array_chunk($compactLegend, 3, true) as $legendChunk)
                            <tr>
                                @foreach ($legendChunk as $code => $label)
                                    <td class="code">{{ $code }}</td>
                                    <td>{{ $label }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                </div>
            </td>
            <td class="meta">
                <div class="panel">
                    <div class="panel-title">Períodos · {{ trans_choice(':count dia letivo|:count dias letivos', $academicYear->schoolDayCount()) }}</div>
                    <table>
                        @forelse ($periodSummary as $period)
                            <tr>
                                <td class="period-name {{ $period['color_class'] }}"><strong>{{ $period['name'] }}</strong></td>
                                <td class="period-dates">{{ $period['starts_at'] }} a {{ $period['ends_at'] }}</td>
                                <td class="school-days">{{ $period['school_days'] }} dias</td>
                            </tr>
                        @empty
                            <tr><td>Nenhum período cadastrado.</td></tr>
                        @endforelse
                    </table>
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
