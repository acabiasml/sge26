<div>
    @use('App\Support\SchoolArchiveCatalog', 'Catalog')
    @php
        $type = Catalog::TYPES[$document->category];
    @endphp
    <div class="card sge-panel-card mb-3">
        <div class="card-body">
            <p class="mb-1">{{ __($type[1]) }} · {{ $document->document_date->format('d/m/Y') }} · {{ $document->reference_year }}</p>
            @if ($document->schoolClass || $document->course)
                <p class="mb-1">{{ collect([$document->schoolClass?->name, $document->course?->name])->filter()->join(' · ') }}</p>
            @endif
            @if ($document->person)<p class="mb-1"><a href="{{ route('school-archive.folder', [$school, $type[0], $document->person]) }}">{{ $document->person->full_name }}</a></p>@endif
            <p class="mb-1">
                <strong>{{ $document->withdrawn_at ? __('Retirado de uso') : __(Catalog::REVIEW_STATUSES[$document->review_status]) }}</strong>
                @if ($document->published_at) · {{ __('Publicado para a comunidade escolar') }} @endif
            </p>
            @if ($document->permanent)<p class="mb-1">{{ __('Guarda permanente') }}</p>
            @elseif ($document->retention_review_on)<p class="mb-1">{{ __('Revisão de guarda em :date', ['date' => $document->retention_review_on->format('d/m/Y')]) }}</p>@endif
            @if ($document->retention_reference)<p class="mb-1">{{ $document->retention_reference }}</p>@endif
            <p class="small mb-2">@include('school-archive.sources', ['sources' => $type[2]])</p>
            <a class="btn btn-primary" href="{{ route('school-archive.download', [$document, $current->number]) }}">{{ __('Baixar versão atual') }}</a>
        </div>
    </div>
    <div class="row">
        @unless ($document->withdrawn_at)
            <div class="col-lg-6 mb-3">
                <section class="card sge-panel-card h-100">
                    <div class="card-header"><h2 class="h6 mb-0">{{ __('Conferência da versão :number', ['number' => $current->number]) }}</h2></div>
                    <form class="card-body" method="POST" action="{{ route('school-archive.review', $document) }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="version" value="{{ $current->number }}">
                        <div class="form-group">
                            <label for="archive-review-status">{{ __('Resultado da conferência') }}</label>
                            <select name="status" id="archive-review-status" class="form-control" required>
                                <option value="">{{ __('Selecione') }}</option>
                                <option value="approved">{{ __('Conferido') }}</option>
                                <option value="needs_review">{{ __('Com inconsistência') }}</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="archive-review-reason">{{ __('Observações ou descrição da inconsistência') }}</label>
                            <textarea name="reason" id="archive-review-reason" class="form-control" rows="2" maxlength="2000">{{ old('reason') }}</textarea>
                        </div>
                        @if (in_array($document->category, Catalog::COMMUNITARY_TYPES, true))
                            <div class="form-group form-check">
                                <input type="checkbox" name="publish" value="1" id="archive-publish" class="form-check-input" @checked($document->published_at)>
                                <label class="form-check-label" for="archive-publish">{{ __('Publicar para a comunidade da escola. Confirmo que este PDF pode ser compartilhado com ela.') }}</label>
                            </div>
                        @endif
                        <button class="btn btn-primary" type="submit">{{ __('Registrar conferência') }}</button>
                    </form>
                </section>
            </div>
            <div class="col-lg-6 mb-3">
                <section class="card sge-panel-card h-100">
                    <div class="card-header"><h2 class="h6 mb-0">{{ __('Nova versão') }}</h2></div>
                    <form class="card-body" method="POST" enctype="multipart/form-data" action="{{ route('school-archive.version', $document) }}">
                        @csrf
                        <div class="form-group">
                            <label for="archive-new-pdf">{{ __('PDF atualizado (até 20 MB)') }}</label>
                            <input type="file" id="archive-new-pdf" name="pdf" accept="application/pdf,.pdf" class="form-control-file" required>
                        </div>
                        <p>{{ __('A versão anterior fica no acervo. A nova passa por conferência antes de ser publicada.') }}</p>
                        <button class="btn btn-outline-primary" type="submit">{{ __('Arquivar versão') }}</button>
                    </form>
                </section>
            </div>
        @endunless
    </div>
    <details class="card sge-panel-card mb-3">
        <summary class="card-header">{{ __('Temporalidade e destinação') }}</summary>
        <div class="card-body">
            <form method="POST" action="{{ route('school-archive.retention', $document) }}">
                @csrf
                @method('PATCH')
                <div class="form-row">
                    @unless ($document->permanent)
                        <div class="form-group col-md-4">
                            <label for="archive-review-on">{{ __('Revisar guarda em') }}</label>
                            <input type="date" id="archive-review-on" name="retention_review_on" class="form-control" value="{{ old('retention_review_on', $document->retention_review_on?->toDateString()) }}">
                        </div>
                    @endunless
                    <div class="form-group col">
                        <label for="archive-retention-basis">{{ __('Referência de temporalidade') }}</label>
                        <input id="archive-retention-basis" name="retention_reference" class="form-control" maxlength="255" required value="{{ old('retention_reference', $document->retention_reference) }}">
                    </div>
                </div>
                <div class="form-group">
                    <label for="archive-retention-reason">{{ __('Motivo e decisão de guarda') }}</label>
                    <textarea id="archive-retention-reason" name="reason" class="form-control" required maxlength="2000" rows="2"></textarea>
                </div>
                <button class="btn btn-outline-primary" type="submit">{{ __('Registrar revisão de guarda') }}</button>
            </form>
            @unless ($document->withdrawn_at)
                <hr>
                <form method="POST" action="{{ route('school-archive.withdraw', $document) }}">
                    @csrf
                    @method('PATCH')
                    <div class="form-group">
                        <label for="archive-withdraw-reason">{{ __('Motivo da retirada de uso') }}</label>
                        <input id="archive-withdraw-reason" name="reason" class="form-control" maxlength="2000" required>
                    </div>
                    <p>{{ __('A retirada encerra a publicação e preserva os arquivos e a trilha.') }}</p>
                    <button class="btn btn-outline-danger" type="submit">{{ __('Retirar de uso') }}</button>
                </form>
            @endunless
        </div>
    </details>
    <div class="card sge-panel-card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">{{ __('Versões arquivadas') }}</h2></div>
        <ul class="list-group list-group-flush">
            @foreach ($versions as $version)
                <li class="list-group-item" wire:key="archive-version-{{ $version->id }}">
                    <a href="{{ route('school-archive.download', [$document, $version->number]) }}">{{ __('Versão :number', ['number' => $version->number]) }} · {{ $version->original_name }}</a>
                    <small class="d-block text-muted text-break">{{ $version->created_at->timezone('America/Cuiaba')->format('d/m/Y H:i') }} · SHA-256 {{ $version->sha256 }}</small>
                </li>
            @endforeach
        </ul>
        @if ($versions->hasPages()) <div class="card-footer">{{ $versions->links() }}</div> @endif
    </div>
    <div class="card sge-panel-card">
        <div class="card-header"><h2 class="h6 mb-0">{{ __('Histórico de operações') }}</h2></div>
        <ul class="list-group list-group-flush">
            @foreach ($events as $event)
                <li class="list-group-item" wire:key="archive-event-{{ $event->id }}">
                    {{ __(Catalog::EVENT_LABELS[$event->action] ?? $event->action) }} · {{ $event->created_at->timezone('America/Cuiaba')->format('d/m/Y H:i') }} · {{ $event->actor?->person?->full_name ?? $event->actor?->name ?? __('Conta removida') }}
                    @if (!empty($event->details['reason']))<div>{{ $event->details['reason'] }}</div>@endif
                    @if (isset($event->details['status']))<small class="d-block">{{ __(Catalog::REVIEW_STATUSES[$event->details['status']]) }}</small>@endif
                </li>
            @endforeach
        </ul>
        @if ($events->hasPages()) <div class="card-footer">{{ $events->links() }}</div> @endif
    </div>
</div>
