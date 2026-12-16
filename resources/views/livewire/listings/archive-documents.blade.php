<div>
    @use('App\Support\SchoolArchiveCatalog', 'Catalog')
    <div class="card sge-panel-card mb-3">
        <div class="card-body">
            <div class="form-row">
                <div class="form-group col-md-7">
                    <label for="archive-search">{{ __('Pesquisar no acervo') }}</label>
                    <input id="archive-search" type="search" class="form-control" wire:model.live.debounce.350ms="filters.q" maxlength="160" placeholder="{{ __('Título, tipo, pessoa, turma, matriz ou arquivo') }}">
                </div>
                <div class="form-group col-md-2">
                    <label for="archive-year">{{ __('Ano') }}</label>
                    <input id="archive-year" type="number" class="form-control" wire:model.change="filters.year" min="1900" max="2100">
                </div>
                <div class="form-group col-md-3">
                    <label for="archive-group">{{ __('Grupo') }}</label>
                    <select id="archive-group" class="form-control" wire:model.live="filters.group">
                        <option value="">{{ __('Todos') }}</option>
                        @foreach (Catalog::GROUPS as $code => $group)
                            <option value="{{ $code }}">{{ __($group) }}</option>
                        @endforeach
                    </select>
                </div>
                @foreach (['category' => ['Tipo', array_map(fn ($type) => $type[1], $types)],
                    'review' => ['Conferência', Catalog::REVIEW_STATUSES],
                    'course' => ['Matriz', $courses->mapWithKeys(fn ($course) => [$course->id => $course->name.' · '.$course->academicYear->reference_year])->all()],
                    'class' => ['Turma', $classes->mapWithKeys(fn ($class) => [$class->id => $class->name.' · '.$class->academicYear->reference_year])->all()]] as $field => [$label, $values])
                    <div class="form-group col-md-3">
                        <label for="archive-{{ $field }}">{{ __($label) }}</label>
                        <select id="archive-{{ $field }}" class="form-control" wire:model.live="filters.{{ $field }}">
                            <option value="">{{ __('Todos') }}</option>
                            @foreach ($values as $key => $value)
                                <option value="{{ $key }}">{{ __($value) }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="form-group col-md-4 mb-0">
                    <label for="archive-withdrawn">{{ __('Registros') }}</label>
                    <select id="archive-withdrawn" class="form-control" wire:model.live="filters.withdrawn">
                        <option value="">{{ __('Em uso') }}</option>
                        <option value="1">{{ __('Incluir retirados de uso') }}</option>
                    </select>
                </div>
                <div class="form-group col-md-4 mb-0">
                    <label for="archive-due">{{ __('Prazo de guarda') }}</label>
                    <select id="archive-due" class="form-control" wire:model.live="filters.due">
                        <option value="">{{ __('Todos') }}</option>
                        <option value="1">{{ __('Vencido ou a revisar em 30 dias') }}</option>
                    </select>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button type="button" class="btn btn-outline-primary" wire:click="clearFilters">{{ __('Limpar filtros') }}</button>
                </div>
            </div>
        </div>
    </div>
    <div class="d-flex flex-wrap sge-page-actions mb-3">
        <a class="btn btn-primary" href="{{ route('school-archive.create', $school) }}">{{ __('Arquivar PDF') }}</a>
        @if (in_array($this->filters['group'], ['institutional', 'governance', ''], true))
            <a class="btn btn-outline-primary" href="{{ route('schools.academic-years.index', $school) }}">{{ __('Calendários e matrizes cadastrados') }}</a>
            <a class="btn btn-outline-primary" href="{{ route('schools.document-authorizations.edit', $school) }}">{{ __('Atos autorizativos') }}</a>
        @endif
    </div>
    @include('school-archive.records', ['records' => $records])
</div>
