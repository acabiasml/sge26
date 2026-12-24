@extends('layouts.app')
@section('title', 'Documentos da turma')
@section('page-title', 'Documentos da turma')
@section('content')
<div class="mb-3">
    <a href="{{ route('technical-programs.edit', $program) }}#section-turmas">← Cadastro do curso</a>
    <h2 class="h5 mt-3">{{ $program->name }} · {{ $class->name }}</h2>
    <p>{{ $program->school->name }} · {{ $class->academicYear->referenceYearsLabel() }} · {{ $course->name }}</p>
    <p class="mb-1"><strong>{{ $program->authorization_act ?: 'Autorização não cadastrada' }}</strong> · {{ $program->official_gazette_reference }}</p>
    <p>Vigência de {{ $program->authorization_starts_at?->format('d/m/Y') ?: '—' }} a {{ $program->authorization_ends_at?->format('d/m/Y') ?: '—' }}.</p>
    <p>O PDF fica disponível para todos os estudantes desta oferta e turma. Novas versões preservam os documentos usados nos registros anteriores.</p>
</div>
@foreach(\App\Support\TechnicalCredentialEvidence::LABELS as $key => $label)
    @php($file = $offerFiles[$key] ?? null)
    <section class="card sge-panel-card mb-3">
        <div class="card-body">
            <h2 class="h6 font-weight-bold">{{ $label }}</h2>
            @if($key === 'authorized_continuation')
                <p class="small mb-2">Necessário para emissão após o fim da vigência original.</p>
            @endif
            @if($file)
                <a href="{{ \App\Support\TechnicalCredentialEvidence::url($file) }}">Conferir PDF {{ isset($file['number']) ? '· versão '.$file['number'] : '· livro de registro' }}</a>
            @endif
            <details class="mt-2" @if(!$file && $key === 'authorization_act') open @endif>
                <summary class="text-primary">{{ $file ? 'Arquivar nova versão' : 'Anexar PDF' }}</summary>
                <form class="mt-3" enctype="multipart/form-data" method="post" action="{{ route('technical-programs.documents.store', [$program, $course, $class]) }}">
                    @csrf
                    <input type="hidden" name="kind" value="{{ $key }}">
                    <input type="hidden" name="scope" value="{{ $scope }}">
                    <div class="form-row align-items-end">
                        <label class="col-sm-4">Data do documento<input type="date" name="document_date" class="form-control" required max="{{ now('America/Cuiaba')->toDateString() }}" value="{{ old('kind') === $key ? old('document_date') : '' }}"></label>
                        <label class="col-sm-5">PDF de até 20 MB<input name="pdf" class="form-control-file" type="file" accept="application/pdf" required></label>
                        <div class="col-sm-3 mb-2"><button class="btn btn-primary">Salvar para a turma</button></div>
                    </div>
                </form>
            </details>
        </div>
    </section>
@endforeach
<a class="btn btn-outline-primary" href="{{ route('technical-class.show', [$class, $course]) }}">Conferir históricos e diplomas da turma</a>
@endsection
