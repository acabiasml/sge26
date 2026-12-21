<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 portrait; margin: 140px 18px 126px; }
        body { font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; color: #111; font-size: 11px; line-height: 1; }
        @include('reports.partials.letterhead-styles')
        .meta-table, .course-rows { border-collapse: collapse; width: 100%; }
        .meta-table { margin-bottom: 2px; }
        .meta-table td { border: .45px solid #d8ccc4; padding: 0 3px; vertical-align: top; }
        .section-title { color: #6f3a29; font-size: 11px; font-weight: 600; margin: 1px 0 0; text-transform: uppercase; page-break-after: avoid; }
        .course-rows { margin: 0 0 2px; table-layout: fixed; }
        .course-rows th, .course-rows td { border: .55px solid #111; padding: 0 3px; vertical-align: middle; }
        .course-rows thead th, .course-rows td.number { white-space: nowrap; }
        .course-rows thead th { background: #f1ede9; font-size: 11px; text-transform: uppercase; }
        .course-rows .module-title { background: #f5f2ef; font-weight: 600; }
        .number, .center { text-align: center; }
        .technical-profile { page-break-inside: auto; }
        .technical-profile td { background: #faf8f6; }
        .technical-profile-text { white-space: pre-line; }
        .technical-history-closing { page-break-inside: avoid; }
        .signatures { border-collapse: collapse; margin-top: 6px; page-break-inside: avoid; width: 100%; table-layout: fixed; }
        .signatures td { border: 0; padding-top: 60px; text-align: center; width: 50%; }
        .signature-line { border-top: .6px solid #111; display: block; margin: 0 14px; padding-top: 6px; }
        .signature-name { display: block; font-weight: 600; }
        .signature-role { display: block; margin-top: 2px; }
        @include('reports.partials.student-document-chrome-styles')
    </style>
</head>
<body>
@include('reports.partials.letterhead', ['title' => $title, 'letterhead' => $letterhead, 'issuedDocument' => $issuedDocument])
@include('reports.partials.student-identification', ['student' => $enrollment->student, 'showCredentialIdentity' => true, 'showStudentEmails' => false])
<div class="section-title">{{ __('Dados do curso') }}</div>
<table class="meta-table">
    <tr><td colspan="2"><strong>{{ __('Ato autorizativo') }}:</strong> {{ $course->technicalProgram->authorizationReference() }}</td></tr>
    <tr>
        <td><strong>{{ __('Data de ingresso') }}:</strong> {{ $enrollment->enrolled_at?->format('d/m/Y') }}</td>
        <td><strong>{{ __('Forma de oferta') }}:</strong> {{ \App\Models\TechnicalProgram::OFFER_MODES[app(\App\Support\TechnicalEnrollmentOffer::class)->resolve($enrollment, $course)] ?? '—' }}</td>
    </tr>
    <tr>
        <td><strong>{{ __('Carga horária') }}:</strong> {{ number_format($modules->sum('hours'), 2, ',', '.') }} h</td>
        <td><strong>{{ __('Conclusão') }}:</strong> {{ $modules->max('completed_at') ? \Carbon\Carbon::parse($modules->max('completed_at'))->format('d/m/Y') : '—' }}</td>
    </tr>
</table>

<div class="section-title">{{ __('Componentes curriculares') }}</div>
<table class="course-rows">
    <thead><tr>
        <th style="width: 72%">{{ __('Componente curricular') }}</th>
        <th style="width: 8%">{{ __('Carga (h)') }}</th>
        <th style="width: 8%">{{ __('Nota') }}</th>
        <th style="width: 12%">{{ __('Freq. (%)') }}</th>
    </tr></thead>
    <tbody>
    @foreach($modules as $module)
        <tr><td colspan="4" class="module-title">{{ $module['name'] }} @if($module['qualification']) · {{ $module['qualification'] }} @endif</td></tr>
        @foreach($module['components'] as $component)
            <tr>
                <td>{{ $component['name'] }}</td>
                <td class="number">{{ $component['hours'] }}</td>
                <td class="number">{{ isset($component['final_average']) ? number_format((float) $component['final_average'], 1, ',', '.') : '—' }}</td>
                <td class="number">{{ $component['attendance_percentage'] ?? '—' }}</td>
            </tr>
        @endforeach
    @endforeach
    </tbody>
</table>
<div class="section-title">{{ __('Perfil profissional e prática') }}</div>
<table class="meta-table technical-profile">
    <tr><td><strong>{{ __('Perfil profissional') }}:</strong><br><span class="technical-profile-text">{{ $issuedDocument->payload['professional_profile'] ?? __('A preencher no cadastro do curso aprovado') }}</span></td></tr>
    <tr><td><strong>{{ __('Prática profissional e estágio') }}:</strong><br><span class="technical-profile-text">{{ $issuedDocument->payload['professional_practice'] ?? __('A preencher no cadastro do curso aprovado') }}</span></td></tr>
</table>
<section class="technical-history-closing">
<div class="section-title">{{ __('Conclusão da formação') }}</div>
<table class="meta-table">
    <tr><td data-pdf-content="technical-history"><strong>{{ __('Titulação ou qualificação') }}:</strong> {{ isset($issuedDocument->payload['module_key']) ? $modules->first()['qualification'] : $course->technicalProgram->graduate_title }}</td></tr>
</table>
<table class="signatures" data-pdf-signatures="technical-history"><tr>
    @include('reports.partials.signature-staff', ['school' => $enrollment->schoolClass->academicYear->school, 'signatureType' => 'secretarial', 'signatureDate' => $issuedDocument->issued_at])
</tr></table>
</section>
@include('reports.partials.document-footer', ['issuedDocument' => $issuedDocument])
</body>
</html>
