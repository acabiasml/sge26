@extends('layouts.app')

@section('title', __('Atestado de conclusão'))
@section('page-title', __('Atestado de conclusão'))

@section('page-actions')
    <a data-navigation-return href="{{ route('document-issuance.index', ['type' => 'completion-attestation']) }}" class="btn btn-sm btn-outline-secondary shadow-sm sge-icon-action" aria-label="{{ __('Voltar à Central de emissão') }}" title="{{ __('Voltar à Central de emissão') }}">
        <i class="fas fa-arrow-left" aria-hidden="true"></i>
    </a>
@endsection

@section('content')
<form method="POST" action="{{ route('people.completion-attestation.store', $person) }}" target="_blank" rel="noopener" data-download-form="true" class="card shadow">
    @csrf
    <div class="card-body">
        <p><strong>{{ __('Estudante') }}</strong> · {{ $person->full_name }}
            @if($person->birth_date) · {{ $person->birth_date->format('d/m/Y') }}@endif
        </p>
        <p>{{ __('Informe a conclusão conforme os registros da escola. O atestado pode ser preparado mesmo sem matrícula ou notas no Beabá.') }}</p>

        @if($errors->any())
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <div class="form-row">
            <div class="form-group col-md-6">
                <label for="completion-school">{{ __('Escola emissora') }}</label>
                <select class="form-control" id="completion-school" name="school_id" required>
                    @if($schools->count() !== 1)<option value="">{{ __('Selecione a escola') }}</option>@endif
                    @foreach($schools as $school)
                        <option value="{{ $school->id }}" @selected((string) old('school_id') === (string) $school->id)>{{ $school->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-3">
                <label for="completion-stage">{{ __('Etapa concluída') }}</label>
                <select class="form-control" id="completion-stage" name="stage" required>
                    <option value="">{{ __('Selecione a etapa') }}</option>
                    @foreach($stages as $key => $stage)
                        <option value="{{ $key }}" @selected(old('stage') === $key)>{{ __($stage) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-3">
                <label for="completion-year">{{ __('Ano letivo de conclusão') }}</label>
                <input class="form-control" id="completion-year" name="completion_year" type="number" min="1900" max="{{ $currentYear }}" step="1" inputmode="numeric" value="{{ old('completion_year') }}" required>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group col-md-4">
                <label for="completion-modality">{{ __('Modalidade (opcional)') }}</label>
                <input class="form-control" id="completion-modality" name="modality" value="{{ old('modality') }}" maxlength="100">
            </div>
            <div class="form-group col-md-8">
                <label for="completion-source">{{ __('Referência no acervo escolar (opcional)') }}</label>
                <input class="form-control" id="completion-source" name="source_reference" value="{{ old('source_reference') }}" maxlength="200" aria-describedby="completion-source-help">
                <small class="form-text text-muted" id="completion-source-help">{{ __('Exemplo: ata de resultados finais, livro 2, folha 15.') }}</small>
            </div>
        </div>

        <div class="form-group">
            <label for="completion-signature">{{ __('Como o documento será assinado?') }}</label>
            <select class="form-control" id="completion-signature" name="signature_mode" aria-describedby="completion-signature-help" required>
                <option value="physical" @selected(old('signature_mode', 'physical') === 'physical')>{{ __('Assinatura física · abrir PDF para impressão') }}</option>
                <option value="digital" @selected(old('signature_mode') === 'digital')>{{ __('Assinatura digital · preparar PDF para assinatura externa') }}</option>
            </select>
            <p class="form-text text-muted mb-0" id="completion-signature-help">
                {{ __('Na via física, colha as assinaturas e os carimbos da direção e da secretaria. Na digital, colha as duas assinaturas ICP-Brasil e arquive o PDF conferido em Assinaturas digitais.') }}
            </p>
        </div>

        <p class="small">
            {{ __('A escola expede o atestado e conserva uma cópia assinada no acervo do estudante.') }}
            <a href="https://www2.camara.leg.br/legin/fed/lei/1996/lei-9394-20-dezembro-1996-362578-normaatualizada-pl.html" target="_blank" rel="noopener">{{ __('Lei nº 9.394/1996, art. 24, VII') }}<span class="sr-only"> {{ __('(abre em nova aba)') }}</span></a>
            · <a href="https://www.iomat.mt.gov.br/portal/edicoes/download/15256#page=61" target="_blank" rel="noopener">{{ __('Portaria SEDUC-MT nº 486/2018, arts. 5º e 6º') }}<span class="sr-only"> {{ __('(abre em nova aba)') }}</span></a>.
        </p>
        <p class="small">{{ __('Para emitir o certificado de conclusão, utilize o fluxo próprio de certificação.') }}
            <x-school-document-regulation articles="art. 1º" />
        </p>

        <div class="custom-control custom-checkbox mb-3">
            <input type="checkbox" class="custom-control-input" id="completion-confirmed" name="confirmed" value="1" @checked(old('confirmed'))>
            <label class="custom-control-label" for="completion-confirmed">{{ __('Conferi no acervo da escola que o estudante concluiu a etapa no ano informado.') }}</label>
        </div>
        <div class="sge-action-buttons">
            <button class="btn btn-outline-primary" type="submit" name="intent" value="preview">
                <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i>{{ __('Gerar prévia') }}
            </button>
            <button class="btn btn-primary" type="submit" name="intent" value="issue">
                <i class="fas fa-check mr-1" aria-hidden="true"></i>{{ __('Emitir atestado') }}
            </button>
        </div>
    </div>
</form>
@endsection
