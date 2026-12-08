<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 portrait; margin: 156px 30px 96px; }
        body { font-size: 13px; line-height: 1.55; color: #222; }
        @include('reports.partials.letterhead-styles')
        .attestation-statement { margin: 28px 0 14px; text-align: justify; }
        .attestation-date { margin: 34px 0 0; text-align: right; }
        .attestation-signatures { width: 100%; table-layout: fixed; page-break-inside: avoid; }
        .attestation-signatures td { width: 50%; padding: 58px 16px 0; text-align: center; }
        .signature-line { display: block; border-top: 1px solid #333; padding-top: 5px; }
        .signature-name, .signature-role { display: block; }
        .signature-name { font-weight: 600; }
        .draft-notice { text-align: center; font-weight: 600; }
    </style>
</head>
<body>
    @php($payload = $issuedDocument->payload)
    @include('reports.partials.letterhead', ['title' => $payload['title']])

    @if($payload['is_draft'] ?? false)<p class="draft-notice">PRÉVIA TEMPORÁRIA · SEM VALOR OFICIAL</p>@endif

    <p class="attestation-statement">
        A unidade escolar <strong>{{ $school->name }}</strong> atesta, para os devidos fins e nos termos do art. 24, inciso VII, da Lei nº 9.394, de 20 de dezembro de 1996, que
        <strong>{{ $person->full_name }}</strong>@if($person->birth_date), com data de nascimento em {{ $person->birth_date->format('d/m/Y') }}@endif@if($person->cpf), CPF {{ $person->cpf }}@endif,
        <strong>concluiu integralmente o {{ $stageLabel }}</strong>@if($payload['modality']), na modalidade {{ $payload['modality'] }},@endif
        nesta unidade escolar, no ano letivo de <strong>{{ $payload['completion_year'] }}</strong>{{ $payload['education_stage'] === \App\Models\AcademicCourse::STAGE_ELEMENTARY ? ' e está apto(a) a cursar o 1º ano do Ensino Médio' : '' }}, conforme os registros de sua vida escolar constantes do acervo da instituição.
    </p>

    @if($payload['source_reference'])<p><strong>Referência no acervo escolar</strong> · {{ $payload['source_reference'] }}.</p>@endif

    <p class="attestation-date">
        @php($location = collect([$school->city, $school->state])->filter()->join(' – '))
        @if($location){{ $location }}, @endif{{ $issuedDocument->issued_at->timezone('America/Cuiaba')->locale('pt_BR')->translatedFormat('j \d\e F \d\e Y') }}.
    </p>

    <table class="attestation-signatures" role="presentation">
        <tr>@include('reports.partials.signature-staff', ['signatureType' => 'secretarial'])</tr>
    </table>

    @include('reports.partials.document-footer')
</body>
</html>
