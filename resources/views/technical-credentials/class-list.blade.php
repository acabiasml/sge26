<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pendências da turma {{ $class->name }} · {{ $course->name }}</title>
<style>
@page {size:A4; margin:14mm}
body{font:15px/1.4 system-ui,sans-serif;max-width:950px;margin:2rem auto;padding:0 1rem;color:#302923}
h1{font-size:1.6em;margin:0}h2{font-size:1.15em;color:#78462c;margin:1.2em 0 .4em}
p{margin:.5em 0}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.3em;border-bottom:1px solid #ccc;vertical-align:top}th{background:#f6f1ec}tr,h2{break-inside:avoid}h2{break-after:avoid}button{float:right;padding:.6em;background:#71412a;color:white;border:0;border-radius:.3em;cursor:pointer}
@media print{body{font:9pt/1.22 sans-serif;padding:0;margin:0}button{display:none}tr{page-break-inside:avoid}}
</style>
</head>
<body>
<button type="button" onclick="window.print()">Imprimir ou salvar em PDF</button>
<p>{{ $school->name }} · Secretaria escolar · {{ now('America/Cuiaba')->format('d/m/Y') }}</p>
<h1>{{ $course->name }} · {{ $class->name }}</h1>
<p>{{ $rows->count() }} matrículas · {{ $rows->where('history_ready', true)->count() }} históricos disponíveis para registro · {{ $rows->where('signed', true)->count() }} históricos assinados · {{ $rows->whereNotNull('diploma')->count() }} diplomas registrados</p>
@foreach([true, false] as $active)
    @php($group = $rows->filter(fn ($row) => $row['enrollment']->isActive() === $active))
    @continue($group->isEmpty())
    <h2>{{ $active ? 'Matrículas vigentes' : 'Conferir vínculos encerrados antes de solicitar documentos' }} ({{ $group->count() }})</h2>
    <table>
        <thead><tr><th style="width:32%">Estudante</th><th style="width:39%">Cadastro para o histórico</th><th>Conferência para o diploma</th></tr></thead>
        <tbody>
        @foreach($group as $row)
            <tr><td>{{ $row['student']->full_name }}
                @if($row['offer_form'] === 'concomitante')<br><small>Concomitante</small>
                @elseif($row['offer_form'] === 'integrado')<br><small>Integrada</small>
                @elseif($row['verified_at_enrollment'])<br><small>Subsequente</small>
                @elseif($row['offer_form'] === 'subsequente')<br><small>Subsequente sugerida · conferir matrícula</small>
                @endif
                @unless($active)<br><strong>{{ $row['enrollment']->statusLabel() }}</strong>@endunless</td>
                <td>{{ implode(' · ', $row['checklist']) ?: 'Sem pendência cadastral' }}
                @if($row['academic'])<br>Conferir {{ implode(' e ', array_keys($row['academic'])) }}.@endif</td>
                <td>@if($row['diploma']) Registrado
                @else
                    {{ implode(' · ', array_filter([
                        $row['verified_at_enrollment'] ? 'Ensino Médio conferido na matrícula' : null,
                        ($row['secondary']['date'] ?? null) ? 'Médio por aprovação plena em '.\Carbon\Carbon::parse($row['secondary']['date'])->format('d/m/Y')
                            : (in_array('Conclusão do Ensino Médio ainda não cadastrada.', $row['reasons']) ? 'Conferir conclusão do Ensino Médio' : null),
                        ...$row['signers'], !$row['signed'] ? ($row['history'] ? 'Arquivar via assinada' : 'Falta histórico assinado') : null,
                    ])) ?: 'Preparar comprovantes' }}
                @endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endforeach
<h2>Roteiro da secretaria</h2>
<p>Para o histórico e o diploma, confira a CIN ou outro documento oficial com foto válido. No histórico, confira também o título de eleitor de maiores de 18 anos ou registre o motivo da dispensa, se aplicável (Resolução Normativa nº 018/2025/CEE-MT, arts. 20, III, e 21, IX). Confira a forma de oferta no vínculo da matrícula e a autorização do curso.</p>
@if($rows->contains(fn ($row) => !empty($row['secondary']['date'])))
<p>Para a aprovação plena verificada no 3º ano, a data considerada nesta conferência fica 15 dias antes do fim do último período.</p>
@endif
<p>Registre o histórico do curso completo, recolha as assinaturas e arquive a via assinada. Na oferta concomitante, confira a conclusão do Ensino Médio e anexe o certificado em PDF. Na subsequente, vale a conferência feita na matrícula. Para cada diploma, confira o código e o comprovante do SISTEC e a titulação. Ato autorizativo da turma · {{ isset($offerFiles['authorization_act']) ? 'arquivado' : 'anexar em Documentos por turma no cadastro do curso' }}.</p>
@if($today > $course->technicalProgram->authorization_ends_at?->toDateString())<p>Continuidade dos estudos · {{ isset($offerFiles['authorized_continuation']) ? 'comprovante arquivado' : 'anexar o comprovante em Documentos por turma' }}.</p>@endif
<p><small>Uso interno. A lista reflete os dados do Beabá na data da consulta. Confirme os documentos já recebidos pela secretaria.</small></p>
</body></html>
