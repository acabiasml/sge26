<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 portrait; margin: 150px 24px 96px; }
        body { font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; color: #2f241f; font-size: 11.6px; line-height: 1.5; }
        @include('reports.partials.letterhead-styles')
        .certificate-text { font-size: 12.4px; text-align: justify; margin: 22px 0; }
        .summary { width: 100%; border-collapse: collapse; margin-top: 14px; }
        .summary th { width: 30%; text-align: left; background: #f6f0ea; color: #2f241f; padding: 6.5px 7px; border: .7px solid #ead8cc; }
        .summary td { padding: 6.5px 7px; border: .7px solid #ead8cc; }
        .signature { margin-top: 84px; width: 100%; }
        .signature td { border: 0; text-align: center; padding-top: 54px; }
        .line { border-top: 1px solid #6b3d2e; display: inline-block; min-width: 260px; padding-top: 6px; }
        .signature-name { display: block; font-weight: 600; }
        .signature-role { display: block; margin-top: 2px; }
    </style>
</head>
<body>
    @php
        $student = $enrollment->student;
        [$subject, $suffix] = match (\App\Support\SchoolGender::fromRecordedValue($student?->school_gender)) {
            \App\Support\SchoolGender::Feminine => ['A estudante', 'a'],
            \App\Support\SchoolGender::Masculine => ['O estudante', 'o'],
            default => ['O(A) estudante', 'o(a)'],
        };
        $courses = $enrollment->courses->pluck('name')->join(' + ') ?: '-';
        $stages = \App\Support\AcademicContextLabel::stages($enrollment->courses);
        $stageHeading = \App\Support\AcademicContextLabel::stageHeading($enrollment->courses);
        $classContext = \App\Support\AcademicContextLabel::classWithStages($class->name, $class->courses);
    @endphp

    @include('reports.partials.letterhead', [
        'title' => 'Atestado de transferência',
        'letterhead' => $letterhead,
        'issuedDocument' => $issuedDocument,
    ])

    <p class="certificate-text">
        Atestamos, para fins de transferência escolar, que <strong>{{ $student?->full_name }}</strong>,
        CPF {{ $student?->formattedCpf() ?? '-' }}, filh{{ $suffix }} de {{ $student?->mother_name ?: '-' }},
        {{ $enrollment->isActive() ? 'encontra-se' : 'esteve' }} matriculad{{ $suffix }} nesta instituição no ano letivo <strong>{{ $academicYear->referenceYearsLabel() }}</strong>,
        na turma <strong>{{ $class->name }}</strong>, {{ mb_strtolower($stageHeading) }} <strong>{{ $stages }}</strong>, vinculada à(s) matriz(es)
        <strong>{{ $courses }}</strong>, com matrícula registrada em
        <strong>{{ $enrollment->enrolled_at?->format('d/m/Y') ?? '-' }}</strong>.
    </p>

    @if ($issuedDocument->payload['next_grade'] ?? null)
        <p class="certificate-text">
            {{ $subject }} está apt{{ $suffix }} a se matricular no <strong>{{ $issuedDocument->payload['next_grade'] }}</strong>.
        </p>
    @endif

    <p class="certificate-text">
        @if ($enrollment->status === \App\Models\StudentEnrollment::STATUS_TRANSFERRED && $enrollment->transferred_at)
            A transferência da matrícula foi registrada em
            <strong>{{ $enrollment->transferred_at->format('d/m/Y') }}</strong>.
            Os registros acadêmicos e de frequência existentes até a data de saída permanecem preservados no Beabá.
        @else
            A emissão deste atestado não altera a situação da matrícula nem efetiva a transferência.
            Qualquer movimentação deverá ser registrada separadamente.
        @endif
    </p>

    <table class="summary">
        <tr><th>Estudante</th><td>{{ $student?->full_name }}</td></tr>
        <tr><th>Escola de origem</th><td>{{ $academicYear->school?->name }}</td></tr>
        <tr><th>Ano letivo</th><td>{{ $academicYear->referenceYearsLabel() }}</td></tr>
        <tr><th>Turma e etapa</th><td>{{ $classContext }}</td></tr>
        <tr><th>Matriz(es)</th><td>{{ $courses }}</td></tr>
        <tr><th>Data da matrícula</th><td>{{ $enrollment->enrolled_at?->format('d/m/Y') ?? '-' }}</td></tr>
        <tr><th>Situação da matrícula</th><td>{{ $enrollment->statusLabel() }}</td></tr>
        @if ($enrollment->status === \App\Models\StudentEnrollment::STATUS_TRANSFERRED && $enrollment->transferred_at)
            <tr><th>Data da transferência</th><td>{{ $enrollment->transferred_at->format('d/m/Y') }}</td></tr>
            <tr><th>Registro feito por</th><td>{{ $enrollment->transferredBy?->full_name ?: '-' }}</td></tr>
        @endif
        <tr><th>Observações</th><td>{{ $enrollment->notes ?: '-' }}</td></tr>
    </table>

    <table class="signature">
        <tr>
            @include('reports.partials.signature-staff', ['school' => $academicYear->school, 'signatureType' => 'secretarial', 'signatureLineClass' => 'line', 'signatureDate' => $issuedDocument->issued_at ?? now()])
        </tr>
    </table>

    @include('reports.partials.document-footer', ['issuedDocument' => $issuedDocument])
</body>
</html>
