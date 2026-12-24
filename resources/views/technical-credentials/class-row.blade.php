@php
    $enrollment = $row['enrollment'];
    $name = $row['student']->full_name;
    $flags = implode(' ', array_keys(array_filter([
        'missing' => $row['checklist'], 'school' => $row['reasons'] || $row['academic'],
        'ended' => !$enrollment->isActive(), 'history' => $row['history_ready'],
        'signed' => $row['history'] && !$row['signed'], 'diploma' => $row['diploma_ready'],
    ])));
@endphp
<div class="tc-item" @if(session('updated_offer') === $enrollment->id) data-updated-offer @endif data-item data-name="{{ $name }}" data-flags="{{ $flags }}">
@if($issuing)
    <form method="post" enctype="multipart/form-data" action="{{ route('technical-class.issue', [$class, $course, $enrollment, $kind]) }}" onsubmit="return false">
        <div class="tc-toolbar">
            <label class="mb-0"><input type="checkbox" data-select checked> <strong>{{ $name }}</strong></label>
            @if($kind === 'history')
                <a target="_blank" rel="noopener" href="{{ route('technical-credentials.history.prepare', [$enrollment, 'course_id' => $course->id, 'preview' => 1]) }}">Prévia <i class="fas fa-external-link-alt small" aria-hidden="true"></i></a>
            @endif
        </div>
        @if($kind === 'diploma' || $school->usesPhysicalRegistry())
            <details class="mt-1" name="dados-estudante">
                <summary>Dados e comprovantes<span class="sr-only"> de {{ $name }}</span></summary>
                <div class="tc-grid mt-2">
                @if($school->usesPhysicalRegistry())
                    <label>Número do registro<input name="registry_number" class="form-control" maxlength="50" required></label>
                    <label>Folha<input name="registry_folio" class="form-control" maxlength="50" required></label>
                @endif
                @if($kind === 'diploma')
                    <label>Código SISTEC<input name="sistec_code" class="form-control" maxlength="100" required></label>
                    <label>Titulação<select name="title_gender" class="form-control" required><option value="">Selecione</option><option value="masculine">Técnico</option><option value="feminine">Técnica</option></select></label>
                    <label>Conferência SISTEC (PDF)<input name="sistec_proof" class="form-control-file" type="file" accept="application/pdf" required></label>
                    @unless($row['verified_at_enrollment'])
                        <label>Certificado do Ensino Médio (PDF)<input name="high_school_certificate" class="form-control-file" type="file" accept="application/pdf" required></label>
                    @endunless
                    @if($today >= '2027-02-01')
                        <label>Matrícula no SISTEC<input name="sistec_enrolled_on" class="form-control" type="date" max="{{ $today }}" required></label>
                        <label>Conclusão no SISTEC<input name="sistec_completed_on" class="form-control" type="date" max="{{ $today }}" required></label>
                        <label>Exceção ao prazo, se aplicável (PDF)<input name="sistec_exception" class="form-control-file" type="file" accept="application/pdf"></label>
                    @endif
                @endif
                </div>
            </details>
        @endif
        <div role="status" data-result></div>
    </form>
@else
    <div class="tc-toolbar">
        <a href="{{ route('people.edit', $row['student']) }}" target="_blank" rel="noopener"><strong>{{ $name }}</strong> <i class="fas fa-external-link-alt small" aria-hidden="true"></i></a>
        <span class="tc-state">
            @if(!$enrollment->isActive()) {{ $enrollment->statusLabel() }}
            @elseif($row['diploma']) Diploma registrado
            @elseif($row['diploma_ready']) Pronto para diploma
            @elseif($row['history']) {{ $row['signed'] ? 'Histórico assinado' : 'Aguardando assinatura' }}
            @elseif($row['history_ready']) Pronto para histórico
            @else Conferir pendências
            @endif
        </span>
    </div>
    @if($row['checklist'])<div>{{ implode(' · ', $row['checklist']) }}</div>@endif
    @include('student-enrollments.technical-offer', ['technicalCourse' => $course, 'suggestion' => $row['offer_form'], 'editable' => $enrollment->isActive() && !$row['diploma']])
    @if($row['verified_at_enrollment'])
        <div class="small">Ensino Médio já conferido pela secretaria na matrícula subsequente.</div>
    @elseif($row['secondary']['date'] ?? null)
        <div class="small">Ensino Médio · aprovação plena verificada · conclusão considerada em {{ \Carbon\Carbon::parse($row['secondary']['date'])->format('d/m/Y') }}</div>
    @endif
    @if(!$row['diploma'] && $row['diploma_issues'])<div class="small"><strong>Diploma</strong> · {{ implode(' ', $row['diploma_issues']) }}</div>@endif
    @if($row['academic'] || $row['authorization'])
        <details><summary>Conferir matrícula e módulos</summary>
            @if($row['authorization'])<p>{{ $row['authorization'] }}</p>@endif
            @foreach($row['academic'] as $module => $issues)
                <strong>{{ $module }}</strong>
                <ul>@foreach($issues as $issue)<li>{{ $issue }}</li>@endforeach</ul>
            @endforeach
            <a href="{{ route('classes.enrollments.index', $class) }}">Abrir matrículas</a>
        </details>
    @endif
    @foreach(['history' => 'Abrir registro do histórico', 'diploma' => 'Abrir registro do diploma'] as $key => $text)
        @if($row[$key])<a class="mr-3" href="{{ route('credential-registry.entry', $row[$key]->registration) }}">{{ $text }}</a>@endif
    @endforeach
@endif
</div>
