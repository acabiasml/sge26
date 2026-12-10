<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 landscape; margin: 20px 24px 108px; }
        body { font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; color: #2f241f; font-size: 11px; line-height: 1.14; }
        @include('reports.partials.letterhead-styles')
        .document-footer { bottom: -86px !important; }
        .letterhead { margin-bottom: 6px; padding-bottom: 5px; }
        .document-title { font-size: 12px; margin-top: 4px; text-transform: uppercase; }
        .document-meta { font-size: 11px; }
        .calendar-subtitle { text-align: center; font-size: 11px; margin: -1px 0 5px; color: #534741; }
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
        .summary { margin-top: 6px; table-layout: fixed; font-size: 11px; line-height: 1.05; }
        .summary td { vertical-align: top; }
        .summary table { table-layout: fixed; }
        .panel { border: .6px solid #d8c8bf; padding: 4px; }
        .panel-title { color: #6B3D2E; font-weight: 600; text-transform: uppercase; font-size: 11px; margin-bottom: 2px; }
        .legend { width: 21%; }
        .legend-table td { padding: 1px 2px; border-bottom: .4px solid #eadfd8; }
        .legend .code { width: 10%; font-weight: 600; color: #6B3D2E; text-align: center; }
        .special-dates { width: 53%; padding-left: 6px; }
        .special-dates td { padding: 1px 2px; border-bottom: .4px solid #eadfd8; }
        .special-dates .date { width: 23%; font-weight: 600; color: #6B3D2E; }
        .meta { width: 26%; padding-left: 6px; color: #534741; }
        .meta .period-name { width: 27%; }
        .meta .period-dates { width: 50%; }
        .meta table td { padding: 1px 2px; border-bottom: .4px solid #eadfd8; }
        .signature { text-align: center; margin-top: 8px; }
        .signature-line { border-top: .7px solid #6B3D2E; margin: 0 14px; padding-top: 4px; font-weight: 600; }
        .signature-space { height: 38px; }
        .signature-date { margin-bottom: 4px; }
        .signature .role { display: block; font-weight: 400; margin-top: 2px; }
    </style>
</head>
<body>
    @php($school = $academicYear->school)

    @include('reports.partials.letterhead', [
        'title' => 'Calendário escolar '.$calendarYearLabel.' - '.$academicYear->name,
        'letterhead' => $letterhead,
        'issuedDocument' => $issuedDocument,
        'verificationUrl' => $verificationUrl,
        'repeatOnEveryPage' => false,
    ])

    <div class="calendar-subtitle">
        Período: {{ $academicYear->starts_at?->format('d/m/Y') }} a {{ $academicYear->ends_at?->format('d/m/Y') }}
        · Dias letivos: {{ $academicYear->schoolDayCount() }}
        · Aprovação: {{ number_format((float) $academicYear->passing_points, 1, ',', '.') }} pontos e {{ $academicYear->minimum_attendance_percentage }}% de frequência
    </div>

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

    <table class="summary">
        <tr>
            <td class="legend">
                <div class="panel">
                    <div class="panel-title">Legenda</div>
                    <table class="legend-table">
                        @foreach (array_chunk($legend, 2, true) as $legendChunk)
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
            <td class="special-dates">
                <div class="panel">
                    <div class="panel-title">Datas especiais do calendário</div>
                    <table>
                        <tr>
                            @forelse (array_chunk($specialDates, max(1, (int) ceil(count($specialDates) / 2))) as $dateColumn)
                                <td>
                                    <table>
                                        @foreach ($dateColumn as $specialDate)
                                            <tr>
                                                <td class="date">{{ $specialDate['date'] }}</td>
                                                <td>{{ $specialDate['description'] }}</td>
                                            </tr>
                                        @endforeach
                                    </table>
                                </td>
                            @empty
                                <td>Nenhuma data especial cadastrada.</td>
                            @endforelse
                        </tr>
                    </table>
                </div>
            </td>
            <td class="meta">
                <div class="panel">
                    <div class="panel-title">Períodos</div>
                    <table>
                        @forelse ($periodSummary as $period)
                            <tr>
                                <td class="period-name {{ $period['color_class'] }}"><strong>{{ $period['name'] }}</strong></td>
                                <td class="period-dates">{{ $period['starts_at'] }} a {{ $period['ends_at'] }}</td>
                                <td>{{ $period['school_days'] }} dias</td>
                            </tr>
                        @empty
                            <tr><td>Nenhum período cadastrado.</td></tr>
                        @endforelse
                    </table>
                </div>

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
