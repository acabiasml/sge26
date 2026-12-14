@extends('layouts.app')

@section('title', __('Documentos oficiais'))
@section('page-title', __('Documentos oficiais'))

@section('content')
    <div>
        @if (auth()->user()->canManagePeople())
        @php
            $documentTabs = [
                'emitidos' => ['label' => __('Emitidos'), 'icon' => 'fa-folder-open'],
                'novo' => ['label' => $sourceDocument ? __('Editar cópia do documento') : __('Novo documento'), 'icon' => 'fa-file-signature'],
            ];
        @endphp
        <x-section-tabs :tabs="$documentTabs" :label="__('Seções dos documentos oficiais')" :default-tab="$sourceDocument || $errors->any() ? 'novo' : 'emitidos'" />
        <div id="section-novo" data-academic-panel="novo" role="tabpanel" class="mb-4">
            <div class="card shadow">
                <div class="card-header py-3">
                    <h2 class="h6 m-0 font-weight-bold text-primary">{{ $sourceDocument ? __('Editar cópia do documento') : __('Novo documento em papel timbrado') }}</h2>
                </div>
                <div class="card-body">
                    @if ($sourceDocument)
                        <div class="alert alert-info">{{ __('Você está reeditando “') }}{{ $sourceDocument->title }}{{ __('”. A emissão criará um novo documento e um novo código de autenticidade.') }}</div>
                    @endif
                    <form method="POST" action="{{ route('official-documents.store') }}" id="official-document-form" data-download-form="true" target="_blank" rel="noopener">
                        @csrf
                        <input type="hidden" name="type" value="{{ old('type', $sourceDocument?->type ?? \App\Models\OfficialDocument::TYPE_OTHER) }}">

                        <div class="row">
                            <div class="col-md-5 form-group">
                                <label for="school_id">{{ __('Escola') }}</label>
                                <select id="school_id" name="school_id" class="form-control @error('school_id') is-invalid @enderror" required>
                                    <option value="">{{ __('Selecione') }}</option>
                                    @foreach ($schools as $school)
                                        <option value="{{ $school->id }}" @selected((int) old('school_id', $sourceDocument?->school_id) === $school->id)>{{ $school->name }}</option>
                                    @endforeach
                                </select>
                                @error('school_id') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                            </div>
                            <div class="col-md-3 form-group">
                                <label for="orientation">{{ __('Orientação') }}</label>
                                <select id="orientation" name="orientation" class="form-control @error('orientation') is-invalid @enderror" required>
                                    <option value="portrait" @selected(old('orientation', $sourceDocument?->orientation ?? 'portrait') === 'portrait')>{{ __('Retrato') }}</option>
                                    <option value="landscape" @selected(old('orientation', $sourceDocument?->orientation) === 'landscape')>{{ __('Paisagem') }}</option>
                                </select>
                                @error('orientation') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                            </div>
                            <div class="col-md-4 form-group">
                                <label for="line_spacing">{{ __('Espaçamento entre linhas') }}</label>
                                <select id="line_spacing" name="line_spacing" class="form-control @error('line_spacing') is-invalid @enderror" required>
                                    <option value="1" @selected((string) old('line_spacing', $sourceDocument?->line_spacing ?? '1.5') === '1')>{{ __('Simples') }}</option>
                                    <option value="1.15" @selected((string) old('line_spacing', $sourceDocument?->line_spacing ?? '1.5') === '1.15')>1,15</option>
                                    <option value="1.5" @selected((string) old('line_spacing', $sourceDocument?->line_spacing ?? '1.5') === '1.5')>1,5</option>
                                    <option value="2" @selected((string) old('line_spacing', $sourceDocument?->line_spacing ?? '1.5') === '2')>{{ __('Duplo') }}</option>
                                </select>
                                @error('line_spacing') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                            </div>
                        </div>

                        @php($letterheadScope = old('letterhead_scope', $sourceDocument?->letterheadScope()))
                        <div class="form-group">
                            <label for="letterhead_scope">{{ __('Cabeçalho') }}</label>
                            <select id="letterhead_scope" name="letterhead_scope" class="form-control @error('letterhead_scope') is-invalid @enderror">
                                <option value="{{ \App\Models\OfficialDocument::LETTERHEAD_SCHOOL }}">{{ __('Cabeçalho da escola') }}</option>
                                <option value="{{ \App\Models\OfficialDocument::LETTERHEAD_MAINTAINER }}" @selected($letterheadScope === \App\Models\OfficialDocument::LETTERHEAD_MAINTAINER)>{{ __('Apenas Centro Técnico') }}</option>
                            </select>
                            @error('letterhead_scope') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                        </div>

                        <div class="form-group">
                            <label for="visibility">{{ __('Visibilidade do documento') }}</label>
                            <select id="visibility" name="visibility" class="form-control @error('visibility') is-invalid @enderror" required>
                                <option value="private" @selected(old('visibility', \App\Models\OfficialDocument::VISIBILITY_PRIVATE) === 'private')>{{ __('Privado — visível apenas para você e administradores') }}</option>
                                <option value="public" @selected(old('visibility', \App\Models\OfficialDocument::VISIBILITY_PRIVATE) === 'public')>{{ __('Público — visível aos vinculados à escola') }}</option>
                            </select>
                            @error('visibility') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                        </div>

                        <div class="form-group">
                            <label for="title">{{ __('Título do documento') }}</label>
                            <input id="title" name="title" class="form-control @error('title') is-invalid @enderror" value="{{ old('title', $sourceDocument?->title) }}" maxlength="255" required>
                            @error('title') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                        </div>

                        <div class="form-group">
                            <label for="content_html">{{ __('Conteúdo') }}</label>
                            <details class="small mb-2">
                                <summary class="text-primary">{{ __('Ajuda do editor') }}</summary>
                                <p id="editor-help" class="text-muted mt-2">{{ __('Insira tabelas e imagens pela barra de ferramentas. Clique numa tabela para editar linhas e colunas; clique numa imagem para redimensionar ou remover.') }}</p>
                            </details>
                            <textarea id="content_html" name="content_html" class="form-control" aria-describedby="editor-help" aria-label="{{ __('Formatação do conteúdo') }}">{{ $editorContent }}</textarea>
                            <p id="editor-feedback" class="small text-danger mt-2" role="alert" hidden></p>
                            @error('content_html') <div class="invalid-feedback d-block">{{ __($message) }}</div> @enderror
                        </div>

                        <div class="form-group">
                            @php($appendPage = (bool) old('append_blank_page', $sourceDocument?->issuedDocument?->payload['append_blank_page'] ?? false))
                            <input type="hidden" name="append_blank_page" id="append_blank_page" value="{{ (int) $appendPage }}">
                            <button type="button" id="blank-page-toggle" class="btn btn-outline-primary btn-sm @if($appendPage) active @endif"
                                    aria-pressed="{{ $appendPage ? 'true' : 'false' }}" aria-describedby="blank-page-help">
                                <i class="far fa-file mr-1" aria-hidden="true"></i>
                                {{ __('Incluir página em branco no final') }}
                                <i class="fas fa-check ml-1" aria-hidden="true" @if(!$appendPage) hidden @endif></i>
                            </button>
                            <p class="small text-muted mt-1 mb-0" id="blank-page-help">{{ __('A página extra mantém o cabeçalho, o rodapé e a numeração.') }}</p>
                            @error('append_blank_page') <div class="invalid-feedback d-block">{{ __($message) }}</div> @enderror
                        </div>

                        <div class="form-group">
                            <label for="official-signature-mode">{{ __('Forma de assinatura') }}</label>
                            <select class="form-control" name="signature_mode" id="official-signature-mode" aria-describedby="official-signature-help">
                                <option value="physical">{{ __('Física · imprimir o PDF') }}</option>
                                <option value="digital">{{ __('Digital · preparar PDF para assinatura externa') }}</option>
                            </select>
                            <p id="official-signature-help" class="small text-muted mt-1 mb-0">{{ __('A emissão gera o código de autenticidade. Para assinatura manual, imprima o PDF. Para assinatura digital, assine com certificado ICP-Brasil e arquive o PDF validado em Assinaturas digitais.') }}</p>
                            <p class="small text-muted mt-1 mb-0">
                                {{ __('Documentos expedidos pela Secretaria Escolar levam as assinaturas da direção e da secretaria. Na via física, use também os carimbos.') }}
                                <a href="https://www.iomat.mt.gov.br/portal/edicoes/download/15256#page=61" target="_blank" rel="noopener">{{ __('Portaria nº 486/2018 da SEDUC-MT (art. 6º)') }}<span class="sr-only"> {{ __('(abre em nova aba)') }}</span></a>
                            </p>
                        </div>
                        <button class="btn btn-primary" type="submit" @disabled($schools->isEmpty())>
                            <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i>
                            {{ __('Emitir documento') }}<span class="sr-only"> {{ __('(abre em nova aba)') }}</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        @endif

        <div id="section-emitidos" @if(auth()->user()->canManagePeople()) data-academic-panel="emitidos" role="tabpanel" @endif class="mb-4">
            <div class="card shadow">
                <div class="card-header py-3">
                    <h2 class="h6 m-0 font-weight-bold text-primary">{{ __('Emitidos') }}</h2>
                </div>
                <livewire:screen-listing screen="documents" />
            </div>
        </div>
    </div>

    @if (auth()->user()->canManagePeople())
        <div class="modal fade" id="insertTableModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="insertTableTitle" aria-describedby="insertTableHelp">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <form id="insertTableForm" data-no-loading="true">
                        <div class="modal-header">
                            <h2 class="modal-title h5" id="insertTableTitle">{{ __('Inserir tabela') }}</h2>
                            <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('Fechar') }}"><span aria-hidden="true">&times;</span></button>
                        </div>
                        <div class="modal-body">
                            <p id="insertTableHelp">{{ __('Informe de 1 a 10 linhas e colunas.') }}</p>
                            <div class="form-group">
                                <label for="tableRows">{{ __('Linhas') }}</label>
                                <input id="tableRows" type="number" class="form-control" min="1" max="10" value="2" required aria-describedby="insertTableHelp">
                            </div>
                            <div class="form-group">
                                <label for="tableColumns">{{ __('Colunas') }}</label>
                                <input id="tableColumns" type="number" class="form-control" min="1" max="10" value="2" required aria-describedby="insertTableHelp">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">{{ __('Cancelar') }}</button>
                            <button type="submit" class="btn btn-primary">{{ __('Inserir tabela') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="modal fade" id="imageDescriptionModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="imageDescriptionTitle" aria-describedby="imageDescriptionHelp">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <form id="imageDescriptionForm" data-no-loading="true">
                        <div class="modal-header">
                            <h2 class="modal-title h5" id="imageDescriptionTitle">{{ __('Descrição da imagem') }}</h2>
                            <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('Fechar') }}"><span aria-hidden="true">&times;</span></button>
                        </div>
                        <div class="modal-body">
                            <div class="form-group">
                                <label for="imageDescriptionTarget">{{ __('Imagem') }}</label>
                                <select id="imageDescriptionTarget" class="form-control"></select>
                            </div>
                            <label for="imageDescriptionInput">{{ __('Descrição da imagem') }}</label>
                            <input id="imageDescriptionInput" class="form-control" maxlength="500" aria-describedby="imageDescriptionHelp">
                            <p class="small text-muted mt-2 mb-0" id="imageDescriptionHelp">{{ __('Descreva a imagem para quem usa leitor de tela. Deixe vazio se ela for decorativa.') }}</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">{{ __('Cancelar') }}</button>
                            <button type="submit" class="btn btn-primary">{{ __('Salvar descrição') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
    @if (auth()->user()->canManagePeople())
    <link rel="stylesheet" href="{{ asset('template/vendor/summernote/summernote-bs4.min.css') }}">
    <link rel="stylesheet" href="{{ asset('template/css/sge-document-editor.css') }}?v={{ filemtime(public_path('template/css/sge-document-editor.css')) }}">
    <script src="{{ asset('template/vendor/summernote/summernote-bs4.min.js') }}"></script>
    <script src="{{ asset('template/vendor/summernote/lang/summernote-'.(app()->getLocale() === 'it' ? 'it-IT' : 'pt-BR').'.min.js') }}"></script>
    <script>
        window.sgeDocumentEditor = {
            language: @js(app()->getLocale() === 'it' ? 'it-IT' : 'pt-BR'),
            imageError: @js(__('Use imagens PNG ou JPEG de até 1 MB e 4096 pixels por lado. O documento aceita até 4 MB de imagens.')),
            localImage: @js(__('Escolha uma imagem do seu dispositivo.')),
            empty: @js(__('Digite o conteúdo do documento antes de gerar o PDF.')),
            busy: @js(__('Aguarde a inserção das imagens.')),
            originalSize: @js(__('Tamanho original')),
            fontUnit: @js(__('Unidade do tamanho da fonte')),
            imageDescription: @js(__('Descrição da imagem')),
            resizeEditor: @js(__('Redimensionar área de edição')),
            insertTable: @js(__('Inserir tabela')),
            imageOption: @js(__('Imagem :number: :description')),
            decorativeImage: @js(__('Sem descrição (decorativa)')),
            noImages: @js(__('Insira uma imagem antes de editar sua descrição.')),
        };
    </script>
    <script src="{{ asset('template/js/sge-document-editor.js') }}?v={{ filemtime(public_path('template/js/sge-document-editor.js')) }}"></script>
    @endif
@endpush
