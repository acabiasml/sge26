@extends('layouts.app')
@use('App\Support\SchoolArchiveCatalog', 'Catalog')
@section('title', __('Secretaria Escolar'))
@section('page-title', __('Secretaria Escolar'))
@section('page-subtitle', $school->name)
@section('page-actions')
    <a class="btn btn-sm btn-outline-primary sge-icon-action" href="{{ route('school-archive.schools') }}" aria-label="{{ __('Selecionar escola') }}" title="{{ __('Selecionar escola') }}">
        <i class="fas fa-school" aria-hidden="true"></i>
    </a>
    <a class="btn btn-sm btn-primary sge-icon-action" href="{{ route('school-archive.create', $school) }}" aria-label="{{ __('Arquivar PDF') }}" title="{{ __('Arquivar PDF') }}">
        <i class="fas fa-file-upload" aria-hidden="true"></i>
    </a>
@endsection

@section('content')
    <div class="row">
        @foreach ($counts as $label => $count)
            @php
                $url = match ($label) {
                    'Livros de escrituração', 'Registros nos livros' => route('credential-registry.index', ['school_id' => $school->id]),
                    'Inconsistências a resolver' => route('school-archive.documents', [$school, 'review' => 'needs_review']),
                    'Diários de anos fechados sem PDF' => route('school-archive.diaries', $school),
                    'Prazos a revisar em até 30 dias' => route('school-archive.documents', [$school, 'due' => 1]),
                    default => route('school-archive.documents', [$school, 'review' => 'pending']),
                };
            @endphp
            <div class="col-6 col-lg-4 mb-3">
                <a class="card sge-panel-card text-decoration-none h-100" href="{{ $url }}">
                    <div class="card-body py-3">
                        <span class="h4 d-block mb-1">{{ $count }}</span>
                        <span>{{ __($label) }}</span>
                    </div>
                </a>
            </div>
        @endforeach
    </div>
    <div class="row">
        <div class="col-lg-7 mb-3">
            <section class="card sge-panel-card h-100">
                <div class="card-header"><h2 class="h6 mb-0">{{ __('Livros de escrituração') }}</h2></div>
                <div class="card-body">
                    <p>{{ $school->usesPhysicalRegistry() ? __('Livro físico. Informe livro, folha, número e data do registro ao expedir.') : __('Livro digital. A expedição oficial atribui número e folha em sequência.') }}</p>
                    <ul class="list-unstyled">
                        @foreach (Catalog::BOOK_ALINEAS as $kind => $alinea)
                            @php($existing = $books->where('kind', $kind))
                            <li class="mb-2">
                                <strong>{{ __(App\Models\CredentialBook::KINDS[$kind]) }}</strong>
                                <small class="text-muted"> · {{ __('art. 5º, VI, :item', ['item' => $alinea]) }}</small>
                                @foreach ($existing as $book)
                                    <a class="ml-1" href="{{ route('credential-registry.show', $book) }}" aria-label="{{ __('Abrir livro :book', ['book' => $book->identifier]) }}">{{ $book->identifier }}</a>
                                @endforeach
                            </li>
                        @endforeach
                    </ul>
                    <div class="d-flex flex-wrap sge-page-actions">
                        <a class="btn btn-outline-primary" href="{{ route('credential-registry.index', ['school_id' => $school->id]) }}">{{ __('Consultar livros') }}</a>
                        <a class="btn btn-primary" href="{{ route('institutional-records.index', ['school' => $school->id]) }}">{{ __('Registrar ato') }}</a>
                    </div>
                </div>
            </section>
        </div>
        <div class="col-lg-5 mb-3">
            <section class="card sge-panel-card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">{{ __('Arquivo e expedição') }}</h2></div>
                <div class="list-group list-group-flush">
                    <a class="list-group-item list-group-item-action" href="{{ route('school-archive.documents', $school) }}">{{ __('Pesquisar no acervo da escola') }}</a>
                    @foreach (Catalog::GROUPS as $group => $label)
                        <a class="list-group-item list-group-item-action" href="{{ in_array($group, Catalog::PERSONAL_GROUPS, true) ? route('school-archive.folders', [$school, $group]) : route('school-archive.documents', [$school, 'group' => $group]) }}">{{ __($label) }}</a>
                    @endforeach
                    <a class="list-group-item list-group-item-action" href="{{ route('schools.document-authorizations.edit', $school) }}">{{ __('Atos autorizativos da escola') }}</a>
                    <a class="list-group-item list-group-item-action" href="{{ route('document-issuance.index') }}">{{ __('Central de Emissão') }}</a>
                    <a class="list-group-item list-group-item-action" href="{{ route('document-signatures.index') }}">{{ __('Assinaturas e validação') }}</a>
                    <a class="list-group-item list-group-item-action" href="{{ route('school-archive.audit', $school) }}">{{ __('Auditoria do acervo') }}</a>
                </div>
            </section>
            <section class="card sge-panel-card">
                <div class="card-header"><h2 class="h6 mb-0">{{ __('Pendências e exportação') }}</h2></div>
                <div class="card-body">
                    <p>{{ trans_choice(':count pendência indicada nos checklists|:count pendências indicadas nos checklists', $pendingChecklist, ['count' => $pendingChecklist]) }}</p>
                    <form method="POST" action="{{ route('school-archive.export', $school) }}">
                        @csrf
                        <label for="archive-export-year">{{ __('Ano de referência do acervo') }}</label>
                        <div class="d-flex align-items-center sge-page-actions">
                            <input class="form-control" type="number" id="archive-export-year" name="year" min="1900" max="2100" value="{{ old('year', now('America/Cuiaba')->year) }}" required>
                            <button type="submit" class="btn btn-outline-primary text-nowrap">{{ __('Exportar ZIP') }}</button>
                        </div>
                        <small class="text-muted">{{ __('Inclui PDFs e índice autorizados para esta visão. Para imprimir um livro, abra seu registro.') }}</small>
                    </form>
                </div>
            </section>
        </div>
    </div>
    <p><a href="{{ Catalog::SOURCES['portaria'][1] }}">{{ Catalog::SOURCES['portaria'][0] }}, {{ __('art. 5º, IV a VII') }}</a></p>
@endsection
